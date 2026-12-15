<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Shared Unit-2 (Veterinary Clinic) upcoming appointment query service.
 * Used identically by both BM2 Overview and Receptionist 2 Overview so they
 * never diverge on date window (Asia/Manila), status filters, or ordering.
 */
final class VetClinicAppointmentQueryService
{
    /**
     * Fetch the next current / upcoming Veterinary Clinic appointments using
     * Asia/Manila date window, prioritizing In Progress, then Confirmed / Pending / Awaiting Customer Response.
     * Excludes unclaimed walk-ins (is_walk_in = 1 AND walk_in_claimed_at IS NULL).
     *
     * @return list<array<string, mixed>>
     */
    public static function getUpcomingAppointments(PDO $db, int $unitId = 2, int $limit = 1): array
    {
        $limit = max(1, $limit);
        $todayManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');

        $rows = [];

        // 1. Active In Progress appointments first (most recently started)
        $inProgStmt = $db->prepare(
            "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                    a.appointment_begin, a.appointment_end, a.notes,
                    a.is_walk_in, a.walk_in_arrived_at, a.walk_in_claimed_at,
                    st.status_name,
                    c.customer_id, c.first_name, c.last_name,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    c.phone, c.phone AS customer_phone,
                    si.invoice_id, si.invoice_status
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             LEFT JOIN service_invoice si ON si.appointment_id = a.appointment_id
             WHERE a.business_unit_id = ?
               AND a.appointment_type = 'medical'
               AND st.status_name = 'In Progress'
               AND NOT (a.is_walk_in = 1 AND a.walk_in_claimed_at IS NULL)
             ORDER BY COALESCE(a.appointment_begin, a.preferred_time) DESC, a.appointment_id DESC
             LIMIT ?"
        );
        $inProgStmt->bindValue(1, $unitId, PDO::PARAM_INT);
        $inProgStmt->bindValue(2, $limit, PDO::PARAM_INT);
        $inProgStmt->execute();
        $rows = $inProgStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $remaining = $limit - count($rows);
        if ($remaining > 0) {
            $upcomingStmt = $db->prepare(
                "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                        a.appointment_begin, a.appointment_end, a.notes,
                        a.is_walk_in, a.walk_in_arrived_at, a.walk_in_claimed_at,
                        st.status_name,
                        c.customer_id, c.first_name, c.last_name,
                        CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                        c.phone, c.phone AS customer_phone,
                        si.invoice_id, si.invoice_status
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 JOIN customer c ON c.customer_id = a.customer_id
                 LEFT JOIN service_invoice si ON si.appointment_id = a.appointment_id
                 WHERE a.business_unit_id = ?
                   AND a.appointment_type = 'medical'
                   AND st.status_name IN ('Checked-In', 'Confirmed', 'Pending', 'Awaiting Customer Response')
                   AND a.preferred_date >= ?
                   AND NOT (a.is_walk_in = 1 AND a.walk_in_claimed_at IS NULL)
                 ORDER BY CASE WHEN st.status_name = 'Checked-In' THEN 0 ELSE 1 END,
                          a.preferred_date ASC, COALESCE(TIME(a.appointment_begin), a.preferred_time, '09:00:00') ASC, a.appointment_id ASC
                 LIMIT ?"
            );
            $upcomingStmt->bindValue(1, $unitId, PDO::PARAM_INT);
            $upcomingStmt->bindValue(2, $todayManila, PDO::PARAM_STR);
            $upcomingStmt->bindValue(3, $remaining, PDO::PARAM_INT);
            $upcomingStmt->execute();
            $upRows = $upcomingStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $rows = array_merge($rows, $upRows);
        }

        return $rows;
    }

    /**
     * Convenience wrapper returning the single top current or upcoming appointment row (or null).
     *
     * @return array<string, mixed>|null
     */
    public static function getCurrentOrUpcomingAppointment(PDO $db, int $unitId = 2): ?array
    {
        $rows = self::getUpcomingAppointments($db, $unitId, 1);
        return $rows[0] ?? null;
    }
}
