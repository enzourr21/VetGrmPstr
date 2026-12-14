<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Units;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Customer in-app notifications (e.g., Receptionist / Business Manager order cancellations).
 */
final class CustomerNotificationService
{
    public const TYPE_ORDER_CANCELLED = 'ORDER_CANCELLED';
    public const TYPE_ORDER_VOIDED = 'ORDER_VOIDED';

    /**
     * Insert a customer notification when an order is cancelled or voided by staff.
     * Safe to call inside an active database transaction.
     */
    public static function notifyOrderCancelled(
        PDO $db,
        int $customerId,
        int $orderId,
        int $businessUnitId,
        string $reason = '',
        string $type = self::TYPE_ORDER_CANCELLED
    ): void {
        if ($customerId <= 0 || $orderId <= 0) {
            return;
        }

        $unitName = self::resolveUnitName($db, $businessUnitId);
        $cleanReason = trim($reason);
        $isVoid = ($type === self::TYPE_ORDER_VOIDED);
        $title = $isVoid
            ? "Order #ORD-{$orderId} Voided"
            : "Order #ORD-{$orderId} Cancelled";

        $actionPhrase = $isVoid ? 'was voided' : 'was cancelled by staff';
        $message = "Your {$unitName} order #ORD-{$orderId} {$actionPhrase}.";
        if ($cleanReason !== '') {
            $message .= " Reason: {$cleanReason}";
        }

        try {
            $stmt = $db->prepare(
                "INSERT INTO customer_notification
                 (customer_id, order_id, business_unit_id, type, title, message, is_read, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 0, UTC_TIMESTAMP())"
            );
            $stmt->execute([
                $customerId,
                $orderId,
                $businessUnitId > 0 ? $businessUnitId : null,
                $type,
                mb_substr($title, 0, 150),
                $message,
            ]);
        } catch (\Throwable $e) {
            // Do not break order cancellation if notification table hasn't been migrated yet in an isolated test DB.
        }
    }

    /**
     * Fetch recent notifications and unread count for an authenticated customer.
     *
     * @return array{unread_count:int, items:list<array<string,mixed>>}
     */
    public static function listForCustomer(PDO $db, int $customerId, int $limit = 15): array
    {
        if ($customerId <= 0) {
            return ['unread_count' => 0, 'items' => []];
        }

        try {
            $cntStmt = $db->prepare(
                "SELECT COUNT(*) FROM customer_notification WHERE customer_id = ? AND is_read = 0"
            );
            $cntStmt->execute([$customerId]);
            $unreadCount = (int)$cntStmt->fetchColumn();

            $lim = max(1, min(50, $limit));
            $stmt = $db->prepare(
                "SELECT notification_id, customer_id, order_id, business_unit_id, type, title, message, is_read, created_at
                 FROM customer_notification
                 WHERE customer_id = ?
                 ORDER BY created_at DESC, notification_id DESC
                 LIMIT {$lim}"
            );
            $stmt->execute([$customerId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $utcTz = new DateTimeZone('UTC');
            $phTz = new DateTimeZone('Asia/Manila');
            $nowPh = new DateTimeImmutable('now', $phTz);

            $items = [];
            foreach ($rows as $r) {
                $createdRaw = (string)($r['created_at'] ?? '');
                $timeLabel = $createdRaw;
                try {
                    $dtPh = (new DateTimeImmutable($createdRaw, $utcTz))->setTimezone($phTz);
                    $diffSec = max(0, $nowPh->getTimestamp() - $dtPh->getTimestamp());
                    if ($diffSec < 60) {
                        $timeLabel = 'Just now';
                    } elseif ($diffSec < 3600) {
                        $mins = (int)floor($diffSec / 60);
                        $timeLabel = $mins . ' min' . ($mins === 1 ? '' : 's') . ' ago';
                    } elseif ($diffSec < 86400) {
                        $hrs = (int)floor($diffSec / 3600);
                        $timeLabel = $hrs . ' hr' . ($hrs === 1 ? '' : 's') . ' ago';
                    } else {
                        $timeLabel = $dtPh->format('M j, Y · g:i A');
                    }
                } catch (\Throwable $e) {
                    // Keep raw fallback
                }

                $oid = $r['order_id'] !== null ? (int)$r['order_id'] : null;
                $items[] = [
                    'notification_id' => (int)$r['notification_id'],
                    'order_id' => $oid,
                    'url' => $oid !== null && $oid > 0 ? "/orders/{$oid}" : '/orders',
                    'type' => (string)$r['type'],
                    'title' => (string)$r['title'],
                    'message' => (string)$r['message'],
                    'is_read' => !empty($r['is_read']),
                    'created_at' => $createdRaw,
                    'time_label' => $timeLabel,
                ];
            }

            return [
                'unread_count' => $unreadCount,
                'items' => $items,
            ];
        } catch (\Throwable $e) {
            return ['unread_count' => 0, 'items' => []];
        }
    }

    /**
     * Mark a single notification as read (strictly scoped to customer_id).
     */
    public static function markRead(PDO $db, int $customerId, int $notificationId): int
    {
        if ($customerId <= 0 || $notificationId <= 0) {
            return 0;
        }
        $upd = $db->prepare(
            "UPDATE customer_notification
             SET is_read = 1
             WHERE notification_id = ? AND customer_id = ? AND is_read = 0"
        );
        $upd->execute([$notificationId, $customerId]);

        $cntStmt = $db->prepare(
            "SELECT COUNT(*) FROM customer_notification WHERE customer_id = ? AND is_read = 0"
        );
        $cntStmt->execute([$customerId]);
        return (int)$cntStmt->fetchColumn();
    }

    /**
     * Mark all notifications as read for a customer.
     */
    public static function markAllRead(PDO $db, int $customerId): int
    {
        if ($customerId <= 0) {
            return 0;
        }
        $upd = $db->prepare(
            "UPDATE customer_notification
             SET is_read = 1
             WHERE customer_id = ? AND is_read = 0"
        );
        $upd->execute([$customerId]);
        return $upd->rowCount();
    }

    private static function resolveUnitName(PDO $db, int $businessUnitId): string
    {
        if ($businessUnitId <= 0) {
            return 'PawCariño';
        }
        try {
            $u = Units::find($businessUnitId);
            if (is_array($u) && !empty($u['business_unit_name'])) {
                return (string)$u['business_unit_name'];
            }
            $st = $db->prepare('SELECT business_unit_name FROM business_unit WHERE business_unit_id = ? LIMIT 1');
            $st->execute([$businessUnitId]);
            $name = (string)$st->fetchColumn();
            if ($name !== '') {
                return $name;
            }
        } catch (\Throwable $e) {
            // Fallback below
        }
        return 'PawCariño';
    }
}
