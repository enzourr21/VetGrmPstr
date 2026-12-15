<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\AppointmentScheduleValidator;
use App\Models\Units;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Aggregates live, customer-scoped data for the Logged-In Customer Homepage (/customer/home).
 * All date/time evaluations and formatted timestamps use Asia/Manila.
 */
final class CustomerHomeService
{
    public const MANILA_TZ = 'Asia/Manila';

    /**
     * Build the full 5-section view model for /customer/home.
     *
     * @return array{
     *   customer_name: string,
     *   metrics: array<string, mixed>,
     *   attention_items: list<array<string, mixed>>,
     *   open_now_units: list<array<string, mixed>>,
     *   pets: list<array<string, mixed>>,
     *   recent_activity: list<array<string, mixed>>,
     *   manila_now_label: string
     * }
     */
    public static function buildHomeData(PDO $db, int $customerId): array
    {
        $manilaTz = new DateTimeZone(self::MANILA_TZ);
        $utcTz = new DateTimeZone('UTC');
        $nowManila = new DateTimeImmutable('now', $manilaTz);

        // Keep 20-minute reschedule proposals reconciled before reading appointment states
        try {
            BookingProposalService::reconcileExpiredProposals($db);
        } catch (Throwable) {
            // Non-fatal
        }

        $customerName = self::fetchCustomerName($db, $customerId);
        $pets = self::fetchPets($db, $customerId);
        $metrics = self::fetchMetrics($db, $customerId, count($pets));
        $attentionItems = self::fetchAttentionItems($db, $customerId, $nowManila, $manilaTz, $utcTz);
        $openNowUnits = self::fetchOpenNowUnits($db, $nowManila);
        $recentActivity = self::fetchRecentActivity($db, $customerId, $manilaTz, $utcTz, 3);

        return [
            'customer_name' => $customerName,
            'metrics' => $metrics,
            'attention_items' => $attentionItems,
            'open_now_units' => $openNowUnits,
            'pets' => $pets,
            'recent_activity' => $recentActivity,
            'manila_now_label' => $nowManila->format('l, M j · g:i A') . ' PHT',
        ];
    }

    private static function fetchCustomerName(PDO $db, int $customerId): string
    {
        $stmt = $db->prepare('SELECT first_name, last_name FROM customer WHERE customer_id = ? LIMIT 1');
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return 'Customer';
        }
        $first = trim((string)($row['first_name'] ?? ''));
        $last = trim((string)($row['last_name'] ?? ''));
        if ($first !== '') {
            return $first;
        }
        return $last !== '' ? $last : 'Customer';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function fetchPets(PDO $db, int $customerId): array
    {
        $stmt = $db->prepare(
            "SELECT pet_id, pet_name, species, breed, sex, weight_kg, image_url
             FROM pet
             WHERE customer_id = ? AND pet_status = 'active'
             ORDER BY pet_name ASC"
        );
        $stmt->execute([$customerId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_values($rows);
    }

    /**
     * @return array{
     *   orders_count: int,
     *   appointments_count: int,
     *   active_appointments_count: int,
     *   pets_count: int,
     *   consultations_count: int,
     *   consultations_url: string
     * }
     */
    private static function fetchMetrics(PDO $db, int $customerId, int $petsCount): array
    {
        $ordersStmt = $db->prepare(
            "SELECT COUNT(*) FROM customer_order WHERE customer_id = ? AND order_status <> 'void'"
        );
        $ordersStmt->execute([$customerId]);
        $ordersCount = (int)$ordersStmt->fetchColumn();

        $apptsStmt = $db->prepare(
            "SELECT COUNT(*) AS total_cnt,
                    COALESCE(SUM(CASE WHEN st.status_name IN ('Pending', 'Awaiting Customer Response', 'Confirmed', 'Checked-In', 'In Progress') THEN 1 ELSE 0 END), 0) AS active_cnt
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.customer_id = ?"
        );
        $apptsStmt->execute([$customerId]);
        $apptRow = $apptsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $appointmentsCount = (int)($apptRow['total_cnt'] ?? 0);
        $activeAppointmentsCount = (int)($apptRow['active_cnt'] ?? 0);

        $consultationsCount = 0;
        $consultationsUrl = '/pets';
        try {
            $consStmt = $db->prepare(
                "SELECT COUNT(*) AS cnt, COUNT(DISTINCT pet_id) AS pet_cnt, MAX(pet_id) AS single_pet_id
                 FROM medical_record
                 WHERE customer_id = ? AND business_unit_id = ?"
            );
            $consStmt->execute([$customerId, VetClinicalWorkflowService::UNIT_ID]);
            $consRow = $consStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $consultationsCount = (int)($consRow['cnt'] ?? 0);
            if ($consultationsCount > 0 && (int)($consRow['pet_cnt'] ?? 0) === 1 && !empty($consRow['single_pet_id'])) {
                $consultationsUrl = '/pets/' . (int)$consRow['single_pet_id'] . '/consultations';
            }
        } catch (Throwable) {
            $consultationsCount = 0;
        }

        return [
            'orders_count' => $ordersCount,
            'appointments_count' => $appointmentsCount,
            'active_appointments_count' => $activeAppointmentsCount,
            'pets_count' => $petsCount,
            'consultations_count' => $consultationsCount,
            'consultations_url' => $consultationsUrl,
        ];
    }

    /**
     * Collect time-sensitive and actionable items for the customer.
     *
     * @return list<array<string, mixed>>
     */
    private static function fetchAttentionItems(
        PDO $db,
        int $customerId,
        DateTimeImmutable $nowManila,
        DateTimeZone $manilaTz,
        DateTimeZone $utcTz
    ): array {
        $items = [];

        // 1. Pending Appointment Reschedule Proposals (20-minute window)
        try {
            $propStmt = $db->prepare(
                "SELECT a.appointment_id, a.proposed_start_at, a.proposal_expires_at,
                        bu.business_unit_name,
                        (SELECT GROUP_CONCAT(DISTINCT p.pet_name ORDER BY p.pet_name SEPARATOR ', ')
                         FROM appointment_pet ap JOIN pet p ON p.pet_id = ap.pet_id
                         WHERE ap.appointment_id = a.appointment_id) AS pets
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 JOIN business_unit bu ON bu.business_unit_id = a.business_unit_id
                 WHERE a.customer_id = ?
                   AND st.status_name = 'Awaiting Customer Response'
                 ORDER BY a.proposal_expires_at ASC, a.appointment_id ASC
                 LIMIT 5"
            );
            $propStmt->execute([$customerId]);
            foreach ($propStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $apptId = (int)$row['appointment_id'];
                $petsLabel = trim((string)($row['pets'] ?? ''));
                $unitName = (string)($row['business_unit_name'] ?? 'Appointment');
                $proposedLabel = self::formatLocalDateTime($row['proposed_start_at'] ?? null, 'M j, Y · g:i A');
                $deadlineLabel = BookingProposalService::formatDeadlineManila(
                    isset($row['proposal_expires_at']) ? (string)$row['proposal_expires_at'] : null,
                    'g:i A'
                );

                $items[] = [
                    'category' => 'proposal',
                    'priority' => 10,
                    'badge_label' => 'Action Needed',
                    'badge_class' => 'warn',
                    'title' => 'Schedule proposal for ' . ($petsLabel !== '' ? $petsLabel : ('Appointment #' . $apptId)),
                    'subtitle' => $unitName . ($proposedLabel !== '' ? (' · Proposed: ' . $proposedLabel) : ''),
                    'meta' => $deadlineLabel !== null ? ('Respond by ' . $deadlineLabel . ' PHT') : 'Awaiting your confirmation',
                    'url' => '/appointments/' . $apptId,
                    'action_label' => 'Review proposal',
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 2. Incomplete Payments: Active online checkout holds
        try {
            $checkoutService = new CheckoutHoldService($db);
            $pendingAttempts = $checkoutService->listPendingPaymentAttemptsForCustomer($customerId);
            foreach ($pendingAttempts as $att) {
                $attId = (int)$att['attempt_id'];
                $unitName = (string)($att['business_unit_name'] ?? 'Shop');
                $amount = (float)($att['expected_amount'] ?? 0);
                $secs = max(0, (int)($att['seconds_remaining'] ?? 0));
                $isRecon = ((string)($att['attempt_status'] ?? '')) === 'reconciliation_required';
                $meta = $isRecon
                    ? 'Payment reconciliation pending'
                    : ('Expires in ' . max(1, (int)ceil($secs / 60)) . ' min');

                $items[] = [
                    'category' => 'payment',
                    'priority' => 20,
                    'badge_label' => $isRecon ? 'Reconciliation' : 'Pending Payment',
                    'badge_class' => 'warn',
                    'title' => 'Unfinished checkout session #' . $attId,
                    'subtitle' => $unitName . ' · ₱' . number_format($amount, 2),
                    'meta' => $meta,
                    'url' => '/checkout/attempts/' . $attId,
                    'action_label' => $isRecon ? 'View session' : 'Continue payment',
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 2b. Incomplete Payments: Non-COD online orders still pending payment
        try {
            $unpaidStmt = $db->prepare(
                "SELECT o.order_id, o.total_amount, o.order_status, bu.business_unit_name,
                        p.payment_method, p.payment_status
                 FROM customer_order o
                 JOIN business_unit bu ON bu.business_unit_id = o.business_unit_id
                 LEFT JOIN (
                     SELECT p_sub.order_id,
                            MAX(CASE WHEN p_sub.payment_type = 'payment' AND p_sub.payment_status = 'completed' THEN p_sub.payment_id END) AS latest_completed_payment_id,
                            MAX(CASE WHEN p_sub.payment_type = 'payment' THEN p_sub.payment_id END) AS latest_payment_id
                     FROM payment p_sub
                     WHERE p_sub.order_id IS NOT NULL
                     GROUP BY p_sub.order_id
                 ) ps ON ps.order_id = o.order_id
                 LEFT JOIN payment p ON p.payment_id = COALESCE(ps.latest_completed_payment_id, ps.latest_payment_id)
                 WHERE o.customer_id = ?
                   AND o.order_status NOT IN ('cancelled', 'void')
                   AND p.payment_method IS NOT NULL
                   AND LOWER(p.payment_method) <> 'cod'
                   AND LOWER(p.payment_status) = 'pending'
                 ORDER BY o.order_date DESC
                 LIMIT 5"
            );
            $unpaidStmt->execute([$customerId]);
            foreach ($unpaidStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $oid = (int)$row['order_id'];
                $items[] = [
                    'category' => 'payment',
                    'priority' => 25,
                    'badge_label' => 'Pending Payment',
                    'badge_class' => 'warn',
                    'title' => 'Order #' . $oid . ' awaiting payment',
                    'subtitle' => (string)$row['business_unit_name'] . ' · ₱' . number_format((float)$row['total_amount'], 2),
                    'meta' => 'Online payment incomplete',
                    'url' => '/orders/' . $oid,
                    'action_label' => 'View order',
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 3. Orders Requiring Attention: Out for Delivery, Ready for Pickup (Awaiting Customer), Delivery Failed
        try {
            $ordStmt = $db->prepare(
                "SELECT o.order_id, o.order_status, o.fulfillment_method, o.total_amount, o.order_date,
                        bu.business_unit_name
                 FROM customer_order o
                 JOIN business_unit bu ON bu.business_unit_id = o.business_unit_id
                 WHERE o.customer_id = ?
                   AND o.order_status IN ('out_for_delivery', 'ready_for_pickup', 'delivery_failed')
                 ORDER BY FIELD(o.order_status, 'delivery_failed', 'out_for_delivery', 'ready_for_pickup'),
                          o.order_date DESC
                 LIMIT 6"
            );
            $ordStmt->execute([$customerId]);
            foreach ($ordStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $oid = (int)$row['order_id'];
                $st = strtolower((string)$row['order_status']);
                [$badgeLabel, $badgeCls, $metaText] = match ($st) {
                    'out_for_delivery' => ['Out for Delivery', 'info', 'Your order is on the way'],
                    'ready_for_pickup' => ['Ready for Pickup', 'ok', 'Awaiting customer pickup at store'],
                    'delivery_failed' => ['Delivery Failed', 'err', 'Delivery attempt unsuccessful — check details'],
                    default => [ucwords(str_replace('_', ' ', $st)), 'warn', 'Order update available'],
                };

                $items[] = [
                    'category' => 'order',
                    'priority' => $st === 'delivery_failed' ? 28 : 30,
                    'badge_label' => $badgeLabel,
                    'badge_class' => $badgeCls,
                    'title' => 'Order #' . $oid . ' · ' . (string)$row['business_unit_name'],
                    'subtitle' => ucfirst((string)$row['fulfillment_method']) . ' · ₱' . number_format((float)$row['total_amount'], 2),
                    'meta' => $metaText,
                    'url' => '/orders/' . $oid,
                    'action_label' => 'View order',
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 4. Upcoming / Imminent Appointments (Confirmed or Checked-In, today or upcoming in Asia/Manila)
        try {
            $todayStr = $nowManila->format('Y-m-d');
            $upStmt = $db->prepare(
                "SELECT a.appointment_id, a.appointment_begin, a.preferred_date, a.preferred_time,
                        st.status_name, bu.business_unit_name,
                        (SELECT GROUP_CONCAT(DISTINCT p.pet_name ORDER BY p.pet_name SEPARATOR ', ')
                         FROM appointment_pet ap JOIN pet p ON p.pet_id = ap.pet_id
                         WHERE ap.appointment_id = a.appointment_id) AS pets
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 JOIN business_unit bu ON bu.business_unit_id = a.business_unit_id
                 WHERE a.customer_id = ?
                   AND st.status_name IN ('Confirmed', 'Checked-In')
                   AND (
                       (a.appointment_begin IS NOT NULL AND DATE(a.appointment_begin) >= ?)
                       OR (a.appointment_begin IS NULL AND a.preferred_date >= ?)
                   )
                 ORDER BY COALESCE(a.appointment_begin, TIMESTAMP(a.preferred_date, COALESCE(a.preferred_time, '00:00:00'))) ASC
                 LIMIT 5"
            );
            $upStmt->execute([$customerId, $todayStr, $todayStr]);
            foreach ($upStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $apptId = (int)$row['appointment_id'];
                $stName = (string)$row['status_name'];
                $petsLabel = trim((string)($row['pets'] ?? ''));
                $unitName = (string)($row['business_unit_name'] ?? 'Appointment');
                $schedLabel = !empty($row['appointment_begin'])
                    ? self::formatLocalDateTime((string)$row['appointment_begin'], 'M j, Y · g:i A')
                    : self::formatPreferredDateTime($row['preferred_date'] ?? null, $row['preferred_time'] ?? null);

                $schedDateOnly = !empty($row['appointment_begin'])
                    ? substr((string)$row['appointment_begin'], 0, 10)
                    : (string)($row['preferred_date'] ?? '');
                $isToday = ($schedDateOnly === $todayStr);

                $items[] = [
                    'category' => 'appointment',
                    'priority' => $stName === 'Checked-In' ? 15 : ($isToday ? 35 : 40),
                    'badge_label' => $stName,
                    'badge_class' => $stName === 'Checked-In' ? 'info' : 'ok',
                    'title' => ($petsLabel !== '' ? $petsLabel : ('Appointment #' . $apptId)) . ' · ' . $unitName,
                    'subtitle' => $schedLabel !== '' ? $schedLabel : 'Scheduled appointment',
                    'meta' => $stName === 'Checked-In' ? 'Currently checked in' : ($isToday ? 'Today' : 'Upcoming appointment'),
                    'url' => '/appointments/' . $apptId,
                    'action_label' => 'View details',
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 5. Unread Customer Notifications (up to 3 most recent)
        try {
            $notifData = CustomerNotificationService::listForCustomer($db, $customerId, 5);
            $unreadAdded = 0;
            foreach ($notifData['items'] ?? [] as $nItem) {
                if (!empty($nItem['is_read'])) {
                    continue;
                }
                $items[] = [
                    'category' => 'notification',
                    'priority' => 50,
                    'badge_label' => 'Unread Update',
                    'badge_class' => 'info',
                    'title' => (string)($nItem['title'] ?? 'Update'),
                    'subtitle' => (string)($nItem['message'] ?? ''),
                    'meta' => (string)($nItem['time_label'] ?? ''),
                    'url' => (string)($nItem['url'] ?? '/orders'),
                    'action_label' => 'View update',
                ];
                $unreadAdded++;
                if ($unreadAdded >= 3) {
                    break;
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        usort($items, static fn(array $a, array $b): int => ((int)$a['priority']) <=> ((int)$b['priority']));

        return $items;
    }

    /**
     * Evaluate live Open Now / Closed status for Pet Store (1), Veterinary Clinic (2),
     * and Grooming Services (3) strictly from operating_hours & business_settings in Asia/Manila.
     *
     * @return list<array<string, mixed>>
     */
    private static function fetchOpenNowUnits(PDO $db, DateTimeImmutable $nowManila): array
    {
        $unitDefs = [
            1 => [
                'default_name' => Units::PET_STORE,
                'cta_label' => 'Browse Catalog',
                'cta_url' => '/shop/1',
                'icon' => 'store',
            ],
            2 => [
                'default_name' => Units::VET_CLINIC,
                'cta_label' => 'Book Vet Visit',
                'cta_url' => '/appointments/new?type=medical',
                'icon' => 'clinic',
            ],
            3 => [
                'default_name' => Units::GROOMING,
                'cta_label' => 'Book Grooming',
                'cta_url' => '/appointments/new?type=grooming',
                'icon' => 'grooming',
            ],
        ];

        $unitNames = [];
        try {
            $uStmt = $db->query(
                "SELECT business_unit_id, business_unit_name
                 FROM business_unit
                 WHERE business_unit_id IN (1, 2, 3) AND business_unit_status = 'active'"
            );
            foreach ($uStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $uRow) {
                $unitNames[(int)$uRow['business_unit_id']] = (string)$uRow['business_unit_name'];
            }
        } catch (Throwable) {
            // Use defaults
        }

        $unitTimezones = [];
        try {
            $tzStmt = $db->query(
                "SELECT business_unit_id, timezone FROM business_settings WHERE business_unit_id IN (1, 2, 3)"
            );
            foreach ($tzStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $tzRow) {
                $tzStr = trim((string)($tzRow['timezone'] ?? ''));
                if ($tzStr !== '' && in_array($tzStr, DateTimeZone::listIdentifiers(), true)) {
                    $unitTimezones[(int)$tzRow['business_unit_id']] = $tzStr;
                }
            }
        } catch (Throwable) {
            // Default to Asia/Manila
        }

        $hoursByUnit = [];
        try {
            $ohStmt = $db->query(
                "SELECT business_unit_id, day_of_week, day_name, is_open, open_time, close_time
                 FROM operating_hours
                 WHERE business_unit_id IN (1, 2, 3)
                 ORDER BY business_unit_id ASC, day_of_week ASC"
            );
            foreach ($ohStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $uId = (int)$row['business_unit_id'];
                $dow = (int)$row['day_of_week'];
                $hoursByUnit[$uId][$dow] = $row;
            }
        } catch (Throwable) {
            $hoursByUnit = [];
        }

        $results = [];
        foreach ($unitDefs as $unitId => $def) {
            $tzName = $unitTimezones[$unitId] ?? self::MANILA_TZ;
            try {
                $unitNow = $nowManila->setTimezone(new DateTimeZone($tzName));
            } catch (Throwable) {
                $unitNow = $nowManila;
            }

            $todayDow = (int)$unitNow->format('N'); // 1 (Mon) .. 7 (Sun)
            $nowTime = $unitNow->format('H:i:s');
            $schedule = $hoursByUnit[$unitId] ?? [];
            $todayRow = $schedule[$todayDow] ?? null;

            $isOpenNow = false;
            $hoursLabel = 'Hours not configured';
            $todayRange = null;

            if ($todayRow !== null && !empty($todayRow['is_open'])) {
                $openNorm = AppointmentScheduleValidator::normalizeTimeString(
                    isset($todayRow['open_time']) ? (string)$todayRow['open_time'] : null
                );
                $closeNorm = AppointmentScheduleValidator::normalizeTimeString(
                    isset($todayRow['close_time']) ? (string)$todayRow['close_time'] : null
                );

                if ($openNorm !== null && $closeNorm !== null && $closeNorm > $openNorm) {
                    $openDisp = self::formatTime12h($openNorm);
                    $closeDisp = self::formatTime12h($closeNorm);
                    $todayRange = $openDisp . ' – ' . $closeDisp;

                    if ($nowTime >= $openNorm && $nowTime < $closeNorm) {
                        $isOpenNow = true;
                        $hoursLabel = 'Today · ' . $todayRange;
                    } elseif ($nowTime < $openNorm) {
                        $hoursLabel = 'Opens today at ' . $openDisp;
                    } else {
                        $hoursLabel = self::findNextOpeningLabel($schedule, $todayDow);
                    }
                }
            } elseif ($schedule !== []) {
                $hoursLabel = self::findNextOpeningLabel($schedule, $todayDow);
            }

            $results[] = [
                'unit_id' => $unitId,
                'name' => $unitNames[$unitId] ?? $def['default_name'],
                'is_open' => $isOpenNow,
                'status_label' => $isOpenNow ? 'Open Now' : 'Closed',
                'hours_label' => $hoursLabel,
                'today_range' => $todayRange,
                'cta_label' => $def['cta_label'],
                'cta_url' => $def['cta_url'],
                'icon' => $def['icon'],
            ];
        }

        return $results;
    }

    /**
     * Find the next configured open day/time after $todayDow.
     *
     * @param array<int, array<string, mixed>> $schedule
     */
    private static function findNextOpeningLabel(array $schedule, int $todayDow): string
    {
        for ($offset = 1; $offset <= 7; $offset++) {
            $nextDow = (($todayDow - 1 + $offset) % 7) + 1;
            $row = $schedule[$nextDow] ?? null;
            if ($row === null || empty($row['is_open'])) {
                continue;
            }
            $openNorm = AppointmentScheduleValidator::normalizeTimeString(
                isset($row['open_time']) ? (string)$row['open_time'] : null
            );
            $closeNorm = AppointmentScheduleValidator::normalizeTimeString(
                isset($row['close_time']) ? (string)$row['close_time'] : null
            );
            if ($openNorm === null || $closeNorm === null || $closeNorm <= $openNorm) {
                continue;
            }
            $openDisp = self::formatTime12h($openNorm);
            if ($offset === 1) {
                return 'Opens tomorrow at ' . $openDisp;
            }
            $dayName = AppointmentScheduleValidator::DAY_NAMES[$nextDow] ?? ('Day ' . $nextDow);
            return 'Opens ' . $dayName . ' at ' . $openDisp;
        }

        return 'Schedule unavailable';
    }

    /**
     * Unified chronological feed merging Orders, Appointments, and Consultations.
     *
     * @return list<array<string, mixed>>
     */
    private static function fetchRecentActivity(
        PDO $db,
        int $customerId,
        DateTimeZone $manilaTz,
        DateTimeZone $utcTz,
        int $limit = 10
    ): array {
        $feed = [];

        // 1. Recent Orders
        try {
            $ordStmt = $db->prepare(
                "SELECT o.order_id, o.order_date, o.fulfillment_method, o.order_status, o.total_amount,
                        bu.business_unit_name
                 FROM customer_order o
                 JOIN business_unit bu ON bu.business_unit_id = o.business_unit_id
                 WHERE o.customer_id = ?
                   AND o.order_status <> 'void'
                 ORDER BY o.order_date DESC, o.order_id DESC
                 LIMIT {$limit}"
            );
            $ordStmt->execute([$customerId]);
            foreach ($ordStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $o) {
                $oid = (int)$o['order_id'];
                $stLower = strtolower((string)$o['order_status']);
                $stClass = in_array($stLower, ['completed', 'delivered', 'picked_up'], true)
                    ? 'ok'
                    : (in_array($stLower, ['cancelled', 'delivery_failed'], true) ? 'err' : ($stLower === 'out_for_delivery' ? 'info' : 'warn'));
                [$ts, $tsLabel] = self::parseUtcToManila((string)$o['order_date'], $utcTz, $manilaTz);

                $feed[] = [
                    'type' => 'order',
                    'type_label' => 'Order',
                    'title' => 'Order #' . $oid,
                    'subtitle' => (string)$o['business_unit_name'] . ' · ' . ucfirst((string)$o['fulfillment_method']),
                    'amount_label' => '₱' . number_format((float)$o['total_amount'], 2),
                    'status_label' => ucwords(str_replace('_', ' ', $stLower)),
                    'status_class' => $stClass,
                    'time_label' => $tsLabel,
                    'sort_ts' => $ts,
                    'url' => '/orders/' . $oid,
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 2. Recent Appointments
        try {
            $apptStmt = $db->prepare(
                "SELECT a.appointment_id, a.appointment_type, a.preferred_date, a.preferred_time,
                        a.appointment_begin, a.created_at, a.updated_at,
                        st.status_name, bu.business_unit_name,
                        (SELECT GROUP_CONCAT(DISTINCT p.pet_name ORDER BY p.pet_name SEPARATOR ', ')
                         FROM appointment_pet ap JOIN pet p ON p.pet_id = ap.pet_id
                         WHERE ap.appointment_id = a.appointment_id) AS pets
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 JOIN business_unit bu ON bu.business_unit_id = a.business_unit_id
                 WHERE a.customer_id = ?
                 ORDER BY COALESCE(a.updated_at, a.created_at) DESC, a.appointment_id DESC
                 LIMIT {$limit}"
            );
            $apptStmt->execute([$customerId]);
            foreach ($apptStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $a) {
                $aid = (int)$a['appointment_id'];
                $rawSt = (string)($a['status_name'] ?? 'Pending');
                $isProcessing = ($rawSt === 'Pending' && empty($a['appointment_begin']));
                $displaySt = match (true) {
                    $isProcessing => 'Processing',
                    $rawSt === 'Awaiting Customer Response' => 'Awaiting Confirmation',
                    default => $rawSt,
                };
                $stClass = match ($rawSt) {
                    'Confirmed', 'In Progress', 'Completed' => 'ok',
                    'Checked-In' => 'info',
                    'Rejected', 'Cancelled', 'No-Show', 'Expired' => 'err',
                    default => 'warn',
                };
                $petsLabel = trim((string)($a['pets'] ?? ''));
                $unitName = (string)($a['business_unit_name'] ?? (($a['appointment_type'] ?? '') === 'medical' ? Units::VET_CLINIC : Units::GROOMING));
                $rawStamp = (string)($a['updated_at'] ?: $a['created_at']);
                [$ts, $tsLabel] = self::parseUtcToManila($rawStamp, $utcTz, $manilaTz);

                $feed[] = [
                    'type' => 'appointment',
                    'type_label' => 'Appointment',
                    'title' => $petsLabel !== '' ? ($petsLabel . ' · ' . $unitName) : ('Appointment #' . $aid),
                    'subtitle' => !empty($a['appointment_begin'])
                        ? ('Scheduled: ' . self::formatLocalDateTime((string)$a['appointment_begin'], 'M j, Y · g:i A'))
                        : ('Preferred: ' . self::formatPreferredDateTime($a['preferred_date'] ?? null, $a['preferred_time'] ?? null)),
                    'amount_label' => null,
                    'status_label' => $displaySt,
                    'status_class' => $stClass,
                    'time_label' => $tsLabel,
                    'sort_ts' => $ts,
                    'url' => '/appointments/' . $aid,
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 3. Recent Veterinary Consultations (strictly customer-safe URL: /customer/consultations/{id})
        try {
            $consStmt = $db->prepare(
                "SELECT mr.medical_record_id, mr.record_number, mr.pet_id, p.pet_name,
                        COALESCE(ce_latest.visit_status, mr.record_status) AS record_status,
                        mr.has_post_finalization_addendum,
                        COALESCE(ce_latest.intake_completed_at, ce_latest.encounter_started_at, mr.initial_assessment_completed_at, mr.encounter_started_at, mr.created_at) AS display_at
                 FROM medical_record mr
                 JOIN pet p ON p.pet_id = mr.pet_id
                 LEFT JOIN clinical_encounter ce_latest
                   ON ce_latest.encounter_id = (
                       SELECT ce_sub.encounter_id
                       FROM clinical_encounter ce_sub
                       WHERE ce_sub.medical_record_id = mr.medical_record_id
                         AND ce_sub.business_unit_id = mr.business_unit_id
                       ORDER BY ce_sub.visit_number DESC, ce_sub.encounter_id DESC
                       LIMIT 1
                   )
                 WHERE mr.customer_id = ?
                   AND mr.business_unit_id = ?
                 ORDER BY display_at DESC, mr.medical_record_id DESC
                 LIMIT {$limit}"
            );
            $consStmt->execute([$customerId, VetClinicalWorkflowService::UNIT_ID]);
            foreach ($consStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
                $recId = (int)$c['medical_record_id'];
                $st = (string)($c['record_status'] ?? 'IN_PROGRESS');
                if (in_array($st, ['FINALIZED', 'REVISED'], true)) {
                    $statusLabel = !empty($c['has_post_finalization_addendum']) ? 'Finalized · Addendum' : 'Finalized';
                    $statusClass = 'ok';
                } else {
                    [$statusLabel, $statusClass] = match ($st) {
                        'AWAITING_TEST_RESULTS' => ['Awaiting Lab Results', 'warn'],
                        'CLOSED_INCOMPLETE' => ['Closed — Incomplete', 'err'],
                        default => ['In Progress', 'info'],
                    };
                }
                [$ts, $tsLabel] = self::parseUtcToManila((string)($c['display_at'] ?? ''), $utcTz, $manilaTz);

                $feed[] = [
                    'type' => 'consultation',
                    'type_label' => 'Consultation',
                    'title' => (string)$c['pet_name'] . ' · ' . (string)$c['record_number'],
                    'subtitle' => Units::VET_CLINIC . ' Consultation',
                    'amount_label' => null,
                    'status_label' => $statusLabel,
                    'status_class' => $statusClass,
                    'time_label' => $tsLabel,
                    'sort_ts' => $ts,
                    'url' => '/customer/consultations/' . $recId,
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        usort($feed, static fn(array $a, array $b): int => ((int)$b['sort_ts']) <=> ((int)$a['sort_ts']));

        return array_slice($feed, 0, $limit);
    }

    /**
     * @return array{0: int, 1: string} [unixTimestamp, formattedManilaString]
     */
    private static function parseUtcToManila(string $raw, DateTimeZone $utcTz, DateTimeZone $manilaTz): array
    {
        $clean = trim($raw);
        if ($clean === '') {
            return [0, ''];
        }
        try {
            $dt = (new DateTimeImmutable($clean, $utcTz))->setTimezone($manilaTz);
            return [$dt->getTimestamp(), $dt->format('M j, Y · g:i A')];
        } catch (Throwable) {
            return [0, $clean];
        }
    }

    private static function formatLocalDateTime(?string $raw, string $format): string
    {
        if ($raw === null || trim($raw) === '') {
            return '';
        }
        try {
            $dt = new DateTimeImmutable(trim($raw), new DateTimeZone(self::MANILA_TZ));
            return $dt->format($format);
        } catch (Throwable) {
            return trim($raw);
        }
    }

    private static function formatPreferredDateTime(?string $date, ?string $time): string
    {
        $d = trim((string)$date);
        $t = trim((string)$time);
        if ($d === '') {
            return '';
        }
        try {
            $dateObj = new DateTimeImmutable($d, new DateTimeZone(self::MANILA_TZ));
            $dateStr = $dateObj->format('M j, Y');
        } catch (Throwable) {
            $dateStr = $d;
        }
        if ($t === '') {
            return $dateStr . ' · Anytime';
        }
        $norm = AppointmentScheduleValidator::normalizeTimeString($t);
        return $dateStr . ' · ' . ($norm !== null ? self::formatTime12h($norm) : $t);
    }

    private static function formatTime12h(string $hhmmss): string
    {
        try {
            $dt = DateTimeImmutable::createFromFormat('!H:i:s', $hhmmss, new DateTimeZone(self::MANILA_TZ));
            if ($dt !== false) {
                return $dt->format('g:i A');
            }
        } catch (Throwable) {
            // Fallback below
        }
        return substr($hhmmss, 0, 5);
    }
}
