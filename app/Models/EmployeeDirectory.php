<?php
declare(strict_types=1);

namespace App\Models;

use PDO;

/**
 * Shared read-only employee directory queries scoped to a single business unit.
 * Reused across Pet Store Receptionist and Delivery Personnel workspaces.
 */
final class EmployeeDirectory
{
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
        $sql = "SELECT e.employee_id, e.first_name, e.last_name, e.position, e.phone, e.employee_status, e.created_at,
                       ua.email,
                       COALESCE(ews.work_status, 'Free') AS work_status
                FROM employee e
                JOIN user_account ua ON ua.user_account_id = e.user_account_id
                LEFT JOIN employee_work_status ews ON ews.employee_id = e.employee_id
                WHERE e.business_unit_id = ?";
        $params = [$unitId];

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
            $sql .= " AND COALESCE(ews.work_status, 'Free') = ?";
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
        $whereSql = 'WHERE e.business_unit_id = ?';
        $params = [$unitId];

        [$searchClause, $searchParams] = self::buildSearchCondition($q);
        if ($searchClause !== '') {
            $whereSql .= ' AND ' . $searchClause;
            array_push($params, ...$searchParams);
        }

        $safeLimit = max(1, min(50, $limit));
        $stmt = $db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position, ua.email,
                    COALESCE(ews.work_status, 'Free') AS work_status
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             LEFT JOIN employee_work_status ews ON ews.employee_id = e.employee_id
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
