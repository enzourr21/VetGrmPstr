<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Computes the Unit-2 Veterinary Clinic Receptionist Overview "Daily Summary" metrics:
 * - Today's Walk-Ins (Asia/Manila, excluding Cancelled / Expired / Rejected)
 * - Today's Reservations (Asia/Manila, excluding Cancelled / Expired / Rejected)
 * - Today's Completed Visits/Appointments (Asia/Manila)
 * - All-time Active Registered Customers
 * - All-time Active Registered Pets
 * - Today's Paid Unit-2 Clinic Item Sales (item line-items only; excludes clinical services & Unit-1 sales)
 */
final class VetClinicDailySummaryService
{
    public const VET_CLINIC_UNIT_ID = 2;

    /**
     * @return array{
     *   today_manila_date: string,
     *   today_manila_label: string,
     *   walk_ins_today: int,
     *   reservations_today: int,
     *   completed_today: int,
     *   total_customers: int,
     *   total_pets: int,
     *   clinic_item_sales_today: float
     * }
     */
    public static function getMetrics(PDO $db, int $unitId = self::VET_CLINIC_UNIT_ID, ?DateTimeImmutable $now = null): array
    {
        $manilaTz = new DateTimeZone('Asia/Manila');
        $utcTz = new DateTimeZone('UTC');

        $todayManila = ($now ?? new DateTimeImmutable('now', $manilaTz))->setTimezone($manilaTz);
        $todayManilaDate = $todayManila->format('Y-m-d');
        $todayManilaLabel = $todayManila->format('M j, Y');

        $dayStartManila = $todayManila->setTime(0, 0, 0);
        $dayStartUtc = $dayStartManila->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $dayEndUtc = $dayStartManila->modify('+1 day')->setTimezone($utcTz)->format('Y-m-d H:i:s');

        // 1. Walk-Ins today (Unit-2 walk-ins logged today in Asia/Manila, excluding Cancelled/Expired/Rejected)
        $walkInsStmt = $db->prepare(
            "SELECT COUNT(*)
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = :unit_id
               AND a.is_walk_in = 1
               AND st.status_name NOT IN ('Cancelled', 'Expired', 'Rejected')
               AND (
                   (a.walk_in_arrived_at IS NOT NULL AND a.walk_in_arrived_at >= :day_start_utc AND a.walk_in_arrived_at < :day_end_utc)
                   OR (a.walk_in_arrived_at IS NULL AND a.preferred_date = :today_date)
               )"
        );
        $walkInsStmt->execute([
            ':unit_id' => $unitId,
            ':day_start_utc' => $dayStartUtc,
            ':day_end_utc' => $dayEndUtc,
            ':today_date' => $todayManilaDate,
        ]);
        $walkInsToday = (int)$walkInsStmt->fetchColumn();

        // 2. Reservations today (Unit-2 pre-booked/scheduled appointments for today in Asia/Manila, excluding Cancelled/Expired/Rejected)
        $reservationsStmt = $db->prepare(
            "SELECT COUNT(*)
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = :unit_id
               AND a.is_walk_in = 0
               AND a.preferred_date = :today_date
               AND st.status_name NOT IN ('Cancelled', 'Expired', 'Rejected')"
        );
        $reservationsStmt->execute([
            ':unit_id' => $unitId,
            ':today_date' => $todayManilaDate,
        ]);
        $reservationsToday = (int)$reservationsStmt->fetchColumn();

        // 3. Completed today (Unit-2 appointments marked Completed for today OR linked to a clinical_encounter finalized today in Asia/Manila)
        $completedStmt = $db->prepare(
            "SELECT COUNT(DISTINCT a.appointment_id)
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = :unit_id
               AND st.status_name NOT IN ('Cancelled', 'Expired', 'Rejected')
               AND (
                   (
                       st.status_name = 'Completed'
                       AND (
                           a.preferred_date = :today_date
                           OR (a.walk_in_arrived_at IS NOT NULL AND a.walk_in_arrived_at >= :day_start_utc_1 AND a.walk_in_arrived_at < :day_end_utc_1)
                       )
                   )
                   OR EXISTS (
                       SELECT 1
                       FROM clinical_encounter ce
                       WHERE ce.appointment_id = a.appointment_id
                         AND ce.business_unit_id = a.business_unit_id
                         AND ce.visit_status = 'FINALIZED'
                         AND ce.finalized_at >= :day_start_utc_2
                         AND ce.finalized_at < :day_end_utc_2
                   )
               )"
        );
        $completedStmt->execute([
            ':unit_id' => $unitId,
            ':today_date' => $todayManilaDate,
            ':day_start_utc_1' => $dayStartUtc,
            ':day_end_utc_1' => $dayEndUtc,
            ':day_start_utc_2' => $dayStartUtc,
            ':day_end_utc_2' => $dayEndUtc,
        ]);
        $completedToday = (int)$completedStmt->fetchColumn();

        // 4. Total active registered customers (all-time, excluding inactive accounts & system guest placeholder)
        $totalCustomers = (int)$db->query(
            "SELECT COUNT(*)
             FROM customer c
             JOIN user_account ua ON ua.user_account_id = c.user_account_id
             WHERE c.customer_status = 'active'
               AND ua.account_status = 'active'
               AND ua.email <> 'guest.walkin@vetgrpet.local'"
        )->fetchColumn();

        // 5. Total active registered pets/patients (all-time)
        $totalPets = (int)$db->query(
            "SELECT COUNT(*)
             FROM pet p
             WHERE p.pet_status = 'active'"
        )->fetchColumn();

        // 6. Clinic Item Sales today:
        //    - Paid Unit-2 product line-items (sale_item + order_item), PLUS
        //    - Paid Unit-2 hybrid invoice `MEDICATION` line-items (`invoice_item.line_total`).
        //    Strictly excludes `SERVICE` rows, waived ₱0.00 invoices, delivery fees,
        //    voided/cancelled transactions, and Unit-1 Pet Store sales.
        $posItemSalesStmt = $db->prepare(
            "SELECT COALESCE(SUM(si.unit_price * si.quantity), 0)
             FROM sale_item si
             JOIN sale s ON s.sale_id = si.sale_id
             JOIN business_product bp ON bp.business_product_id = si.business_product_id
             WHERE s.business_unit_id = :unit_id_1
               AND bp.business_unit_id = :unit_id_2
               AND s.sale_status = 'completed'
               AND EXISTS (
                   SELECT 1
                   FROM payment p
                   WHERE p.sale_id = s.sale_id
                     AND p.payment_type = 'payment'
                     AND p.payment_status = 'completed'
                     AND COALESCE(p.collected_at, p.payment_date) >= :day_start_utc
                     AND COALESCE(p.collected_at, p.payment_date) < :day_end_utc
               )"
        );
        $posItemSalesStmt->execute([
            ':unit_id_1' => $unitId,
            ':unit_id_2' => $unitId,
            ':day_start_utc' => $dayStartUtc,
            ':day_end_utc' => $dayEndUtc,
        ]);
        $posItemSalesToday = (float)$posItemSalesStmt->fetchColumn();

        $orderItemSalesStmt = $db->prepare(
            "SELECT COALESCE(SUM(oi.unit_price * oi.quantity), 0)
             FROM order_item oi
             JOIN customer_order co ON co.order_id = oi.order_id
             JOIN business_product bp ON bp.business_product_id = oi.business_product_id
             WHERE co.business_unit_id = :unit_id_1
               AND bp.business_unit_id = :unit_id_2
               AND co.order_status NOT IN ('cancelled', 'void')
               AND EXISTS (
                   SELECT 1
                   FROM payment p
                   WHERE p.order_id = co.order_id
                     AND p.payment_type = 'payment'
                     AND p.payment_status = 'completed'
                     AND COALESCE(p.collected_at, p.payment_date) >= :day_start_utc
                     AND COALESCE(p.collected_at, p.payment_date) < :day_end_utc
               )"
        );
        $orderItemSalesStmt->execute([
            ':unit_id_1' => $unitId,
            ':unit_id_2' => $unitId,
            ':day_start_utc' => $dayStartUtc,
            ':day_end_utc' => $dayEndUtc,
        ]);
        $orderItemSalesToday = (float)$orderItemSalesStmt->fetchColumn();

        $invoiceMedSalesStmt = $db->prepare(
            "SELECT COALESCE(SUM(ii.line_total), 0)
             FROM invoice_item ii
             JOIN service_invoice si ON si.invoice_id = ii.invoice_id
             JOIN appointment a ON a.appointment_id = si.appointment_id
             WHERE a.business_unit_id = :unit_id
               AND si.invoice_status = 'paid'
               AND si.is_waived = 0
               AND si.total_amount > 0
               AND ii.item_type = 'MEDICATION'
               AND (
                   EXISTS (
                       SELECT 1
                       FROM payment p
                       WHERE p.invoice_id = si.invoice_id
                         AND p.payment_type = 'payment'
                         AND p.payment_status = 'completed'
                         AND COALESCE(p.collected_at, p.payment_date) >= :day_start_utc_1
                         AND COALESCE(p.collected_at, p.payment_date) < :day_end_utc_1
                   )
                   OR (
                       NOT EXISTS (
                           SELECT 1
                           FROM payment p2
                           WHERE p2.invoice_id = si.invoice_id
                             AND p2.payment_type = 'payment'
                             AND p2.payment_status = 'completed'
                       )
                       AND COALESCE(si.invoice_date, si.updated_at) >= :day_start_utc_2
                       AND COALESCE(si.invoice_date, si.updated_at) < :day_end_utc_2
                   )
               )"
        );
        $invoiceMedSalesStmt->execute([
            ':unit_id' => $unitId,
            ':day_start_utc_1' => $dayStartUtc,
            ':day_end_utc_1' => $dayEndUtc,
            ':day_start_utc_2' => $dayStartUtc,
            ':day_end_utc_2' => $dayEndUtc,
        ]);
        $invoiceMedSalesToday = (float)$invoiceMedSalesStmt->fetchColumn();

        $clinicItemSalesToday = round($posItemSalesToday + $orderItemSalesToday + $invoiceMedSalesToday, 2);

        return [
            'today_manila_date' => $todayManilaDate,
            'today_manila_label' => $todayManilaLabel,
            'walk_ins_today' => $walkInsToday,
            'reservations_today' => $reservationsToday,
            'completed_today' => $completedToday,
            'total_customers' => $totalCustomers,
            'total_pets' => $totalPets,
            'clinic_item_sales_today' => $clinicItemSalesToday,
        ];
    }
}
