<?php
declare(strict_types=1);

namespace App\Models;

use App\Services\EmployeeAttendanceService;
use PDO;

/**
 * Shared read-only employee directory queries scoped to a single business unit.
 * Reused across Pet Store Receptionist, Delivery Personnel, and Manager/Clinical workspaces.
 */
final class EmployeeDirectory
{
    public static function todayManilaDate(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
    }

    /**
     * Left-join clause for today's active (unchecked-out) attendance record.
     * Caller must bind `todayManilaDate()` for the single `?` placeholder.
     */
    public static function attendanceJoinSql(string $empAlias = 'e', string $attAlias = 'ea_today'): string
    {
        return "LEFT JOIN employee_attendance {$attAlias}
                  ON {$attAlias}.employee_id = {$empAlias}.employee_id
                 AND {$attAlias}.business_unit_id = {$empAlias}.business_unit_id
                 AND {$attAlias}.attendance_date = ?
                 AND {$attAlias}.check_out_time IS NULL";
    }

    /**
     * Canonical attendance-backed work status SQL expression:
     * - Inactive account/employee -> 'Inactive'
     * - Not checked in today (or checked out) -> 'Off Duty'
     * - Checked in & occupied / active clinical, grooming, or delivery task -> 'Busy'
     * - Checked in & available -> 'Free'
     */
    public static function workStatusSql(
        string $empAlias = 'e',
        ?string $uaAlias = 'ua',
        string $attAlias = 'ea_today'
    ): string {
        $inactiveCond = $uaAlias !== null
            ? "{$empAlias}.employee_status <> 'active' OR {$uaAlias}.account_status <> 'active'"
            : "{$empAlias}.employee_status <> 'active'";

        return "CASE
            WHEN {$inactiveCond} THEN 'Inactive'
            WHEN (
                LOWER(TRIM(COALESCE({$empAlias}.position, ''))) = 'delivery personnel'
                OR EXISTS (
                    SELECT 1 FROM account_role ar_dp
                    JOIN role r_dp ON r_dp.role_id = ar_dp.role_id
                    WHERE ar_dp.user_account_id = {$empAlias}.user_account_id
                      AND r_dp.role_name = 'DELIVERY_PERSONNEL'
                )
            ) AND NOT EXISTS (
                SELECT 1 FROM account_role ar_br
                JOIN role r_br ON r_br.role_id = ar_br.role_id
                WHERE ar_br.user_account_id = {$empAlias}.user_account_id
                  AND r_br.role_name IN (
                      'BUSINESS_MANAGER', 'RECEPTIONIST',
                      'VETERINARIAN_WORKSPACE', 'VETERINARIAN',
                      'VETERINARY_NURSE_WORKSPACE', 'NURSE',
                      'VETERINARY_TECHNICIAN_WORKSPACE', 'TECHNICIAN',
                      'SALON_WORKER'
                  )
            ) THEN (
                CASE
                    WHEN EXISTS (
                        SELECT 1 FROM delivery_attempt da_b
                        WHERE da_b.courier_employee_id = {$empAlias}.employee_id
                          AND da_b.outcome = 'in_progress'
                    ) THEN 'Busy'
                    ELSE 'Free'
                END
            )
            WHEN {$attAlias}.attendance_id IS NULL THEN 'Off Duty'
            WHEN {$attAlias}.attendance_status = 'occupied_on_duty'
                 OR ({$empAlias}.business_unit_id = 2 AND EXISTS (
                     SELECT 1 FROM medical_record mr_b
                     WHERE mr_b.business_unit_id = 2
                       AND mr_b.attending_employee_id = {$empAlias}.employee_id
                       AND mr_b.record_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')
                 ))
                 OR ({$empAlias}.business_unit_id = 3 AND EXISTS (
                     SELECT 1 FROM appointment_grooming_participant agp_b
                     JOIN appointment a_b ON a_b.appointment_id = agp_b.appointment_id
                     JOIN appointment_status st_b ON st_b.appointment_status_id = a_b.appointment_status_id
                     WHERE agp_b.employee_id = {$empAlias}.employee_id
                       AND a_b.business_unit_id = 3
                       AND st_b.status_name = 'In Progress'
                 ))
                 OR EXISTS (
                     SELECT 1 FROM delivery_attempt da_b
                     WHERE da_b.courier_employee_id = {$empAlias}.employee_id
                       AND da_b.outcome = 'in_progress'
                 )
            THEN 'Busy'
            ELSE 'Free'
        END";
    }

    /**
     * Normalize legacy work-status filter strings (e.g., 'Not Present' -> 'Off Duty').
     */
    public static function normalizeStatusFilter(string $wsFilter): string
    {
        $trimmed = trim($wsFilter);
        if ($trimmed === 'Not Present') {
            return 'Off Duty';
        }
        if ($trimmed === 'On Duty') {
            return 'Busy';
        }
        return $trimmed;
    }

    /**
     * List employees for a business unit with optional search, position, and work status filters.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listByUnit(
        PDO $db,
        int $unitId,
        string $q = '',
        string $posFilter = '',
        string $wsFilter = ''
    ): array {
        EmployeeAttendanceService::reconcileExpiredShifts($db);
        $todayManila = self::todayManilaDate();
        $attJoin = self::attendanceJoinSql('e', 'ea_today');
        $workStatusExpr = self::workStatusSql('e', 'ua', 'ea_today');
        $wsFilter = self::normalizeStatusFilter($wsFilter);

        $sql = "SELECT e.employee_id, e.first_name, e.last_name, e.position, e.phone, e.employee_status, e.created_at,
                       ua.email,
                       {$workStatusExpr} AS work_status
                FROM employee e
                JOIN user_account ua ON ua.user_account_id = e.user_account_id
                {$attJoin}
                WHERE e.business_unit_id = ?";
        $params = [$todayManila, $unitId];

        [$searchClause, $searchParams] = self::buildSearchCondition($q);
        if ($searchClause !== '') {
            $sql .= ' AND ' . $searchClause;
            array_push($params, ...$searchParams);
        }
        if ($posFilter !== '') {
            $sql .= ' AND e.position = ?';
            $params[] = $posFilter;
        }
        if ($wsFilter !== '') {
            $sql .= " AND ({$workStatusExpr}) = ?";
            $params[] = $wsFilter;
        }

        $sql .= ' ORDER BY e.last_name ASC, e.first_name ASC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Return up to $limit autocomplete suggestions for a business unit's employees.
     *
     * @return array<int, array{employee_id:int, code:string, label:string, value:string, sub:string, work_status:string}>
     */
    public static function suggestByUnit(PDO $db, int $unitId, string $q = '', int $limit = 8): array
    {
        EmployeeAttendanceService::reconcileExpiredShifts($db);
        $todayManila = self::todayManilaDate();
        $attJoin = self::attendanceJoinSql('e', 'ea_today');
        $workStatusExpr = self::workStatusSql('e', 'ua', 'ea_today');

        $whereSql = 'WHERE e.business_unit_id = ?';
        $params = [$todayManila, $unitId];

        [$searchClause, $searchParams] = self::buildSearchCondition($q);
        if ($searchClause !== '') {
            $whereSql .= ' AND ' . $searchClause;
            array_push($params, ...$searchParams);
        }

        $safeLimit = max(1, min(50, $limit));
        $stmt = $db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position, ua.email,
                    {$workStatusExpr} AS work_status
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             {$attJoin}
             {$whereSql}
             ORDER BY e.last_name ASC, e.first_name ASC, e.employee_id ASC
             LIMIT {$safeLimit}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $suggestions = [];
        foreach ($rows as $row) {
            $fullName = trim((string)$row['first_name'] . ' ' . (string)$row['last_name']);
            $code = 'EMP-' . str_pad((string)$row['employee_id'], 4, '0', STR_PAD_LEFT);
            $suggestions[] = [
                'employee_id' => (int)$row['employee_id'],
                'code' => $code,
                'label' => $fullName,
                'value' => $fullName,
                'sub' => trim((string)$row['position']) . ' · ' . trim((string)$row['email']),
                'work_status' => (string)$row['work_status'],
            ];
        }

        return $suggestions;
    }

    /**
     * Return distinct non-empty employee positions for a business unit.
     *
     * @return array<int, string>
     */
    public static function distinctPositionsByUnit(PDO $db, int $unitId): array
    {
        $posStmt = $db->prepare(
            "SELECT DISTINCT position
             FROM employee
             WHERE business_unit_id = ? AND position IS NOT NULL AND position != ''
             ORDER BY position ASC"
        );
        $posStmt->execute([$unitId]);
        return $posStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    }

    /**
     * @return array{0:string, 1:array<int, mixed>}
     */
    private static function buildSearchCondition(string $q): array
    {
        if ($q === '') {
            return ['', []];
        }

        $cleanQ = strtoupper(ltrim($q, '#'));
        if (str_starts_with($cleanQ, 'EMP-')) {
            $cleanQ = ltrim(substr($cleanQ, 4), '0');
        }
        $numId = ($cleanQ !== '' && ctype_digit($cleanQ)) ? (int)$cleanQ : 0;
        $likeQ = "%{$q}%";

        $clauses = [
            'e.first_name LIKE ?',
            'e.last_name LIKE ?',
            "CONCAT(e.first_name, ' ', e.last_name) LIKE ?",
            'ua.email LIKE ?',
            'e.position LIKE ?',
            "CONCAT('EMP-', LPAD(e.employee_id, 4, '0')) LIKE ?",
        ];
        $params = [$likeQ, $likeQ, $likeQ, $likeQ, $likeQ, $likeQ];

        if ($numId > 0) {
            $clauses[] = 'e.employee_id = ?';
            $params[] = $numId;
        }

        return ['(' . implode(' OR ', $clauses) . ')', $params];
    }
}
