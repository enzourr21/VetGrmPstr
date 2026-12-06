<?php
declare(strict_types=1);

/**
 * PawCariño — Employee Attendance Foundation Regression Suite (DB-Free)
 *
 * Uses an in-memory PDO test double with transactional snapshot/rollback and schema-constraint
 * enforcement to verify all attendance foundation behaviors, policies, edge cases, timezone
 * boundaries, authorization boundaries, rollbacks, and view rendering without MySQL.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Services\EmployeeAttendanceService;

$passed = 0;
$failed = 0;

function check(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " [{$detail}]" : '') . "\n";
    }
}

function expectCode(callable $fn, int $expectedCode): bool
{
    try {
        $fn();
        return false;
    } catch (RuntimeException $e) {
        return $e->getCode() === $expectedCode;
    }
}

final class AttendanceFakeStmt extends PDOStatement
{
    private AttendanceFakePdo $db;
    private string $sql;
    /** @var list<array<string,mixed>> */
    private array $rows = [];
    private int $cursor = 0;
    private int $affected = 0;

    public function __construct(AttendanceFakePdo $db, string $sql)
    {
        $this->db = $db;
        $this->sql = $sql;
    }

    public function execute(?array $params = null): bool
    {
        $res = $this->db->dispatch($this->sql, $params ?? []);
        $this->rows = $res['rows'];
        $this->affected = $res['affected'];
        $this->cursor = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $out = array_slice($this->rows, $this->cursor);
        $this->cursor = count($this->rows);
        return $out;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return false;
        }
        $vals = array_values($row);
        return $vals[$column] ?? false;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }
}

final class AttendanceFakePdo extends PDO
{
    private bool $txActive = false;
    /** @var ?array<string,mixed> */
    private ?array $txSnapshot = null;
    private int $lastId = 0;

    /** @var ?Closure(string,array<int,mixed>,self):void */
    public ?Closure $beforeSql = null;
    /** @var ?Closure(string,array<int,mixed>,self):?int */
    public ?Closure $overrideAffected = null;

    /** @var array<string,mixed> */
    public array $state = [
        'business_unit' => [],
        'business_settings' => [],
        'operating_hours' => [],
        'user_account' => [],
        'employee' => [],
        'account_role' => [],
        'employee_attendance_request' => [],
        'employee_attendance' => [],
        'audit_log' => [],
        'seq' => ['request' => 100, 'attendance' => 500, 'audit' => 900],
    ];

    public function __construct()
    {
    }

    public function snapshot(): array
    {
        return unserialize(serialize($this->state));
    }

    public function inTransaction(): bool
    {
        return $this->txActive;
    }

    public function beginTransaction(): bool
    {
        if ($this->txActive) {
            throw new PDOException('Already in transaction');
        }
        $this->txSnapshot = $this->snapshot();
        $this->txActive = true;
        return true;
    }

    public function commit(): bool
    {
        $this->txActive = false;
        $this->txSnapshot = null;
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->txSnapshot !== null) {
            $this->state = $this->txSnapshot;
        }
        $this->txActive = false;
        $this->txSnapshot = null;
        return true;
    }

    public function exec(string $statement): int|false
    {
        return 0;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string)$this->lastId;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new AttendanceFakeStmt($this, $query);
    }

    private function norm(string $sql): string
    {
        return trim((string)preg_replace('/\s+/', ' ', $sql));
    }

    private function hasRole(int $uid, string $roleName, int $unitId): bool
    {
        foreach ($this->state['account_role'] as $ar) {
            if ((int)$ar['user_account_id'] === $uid && (int)$ar['business_unit_id'] === $unitId && $ar['role_name'] === $roleName) {
                return true;
            }
        }
        return false;
    }

    private function findEmpByUser(int $uid): ?array
    {
        foreach ($this->state['employee'] as $emp) {
            if ((int)$emp['user_account_id'] === $uid) {
                return $emp;
            }
        }
        return null;
    }

    /**
     * @param array<int,mixed> $params
     * @return array{rows:list<array<string,mixed>>, affected:int}
     */
    public function dispatch(string $sql, array $params): array
    {
        $norm = $this->norm($sql);
        if ($this->beforeSql !== null) {
            ($this->beforeSql)($norm, $params, $this);
        }

        // ---- SETTINGS & OPERATING HOURS ----
        if (str_starts_with($norm, 'SELECT timezone FROM business_settings WHERE business_unit_id = ?')) {
            $buId = (int)$params[0];
            $row = $this->state['business_settings'][$buId] ?? null;
            return ['rows' => $row !== null ? [$row] : [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT is_open, open_time, close_time, day_name FROM operating_hours WHERE business_unit_id = ? AND day_of_week = ?')) {
            [$buId, $dow] = [(int)$params[0], (int)$params[1]];
            $key = $buId . ':' . $dow;
            $row = $this->state['operating_hours'][$key] ?? null;
            return ['rows' => $row !== null ? [$row] : [], 'affected' => 0];
        }

        // ---- AUTH / EMPLOYEE ELIGIBILITY SELECTS ----
        if (str_starts_with($norm, 'SELECT e.employee_id FROM user_account ua JOIN employee e') && str_contains($norm, "r.role_name = 'BUSINESS_MANAGER'")) {
            [$unitId, $uid, $empUnitId] = [(int)$params[0], (int)$params[1], (int)$params[2]];
            $ua = $this->state['user_account'][$uid] ?? null;
            $bu = $this->state['business_unit'][$unitId] ?? null;
            $emp = $this->findEmpByUser($uid);
            if (
                $ua && $ua['account_status'] === 'active'
                && $bu && $bu['business_unit_status'] === 'active'
                && $emp && $emp['employee_status'] === 'active'
                && ($emp['business_unit_id'] === null || (int)$emp['business_unit_id'] === $empUnitId)
                && $this->hasRole($uid, 'BUSINESS_MANAGER', $unitId)
            ) {
                return ['rows' => [['employee_id' => (int)$emp['employee_id']]], 'affected' => 0];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT e.employee_id FROM user_account ua JOIN business_unit bu') && str_contains($norm, 'ua.is_super_admin = 1')) {
            [$unitId, $uid] = [(int)$params[0], (int)$params[1]];
            $ua = $this->state['user_account'][$uid] ?? null;
            $bu = $this->state['business_unit'][$unitId] ?? null;
            if ($ua && $ua['account_status'] === 'active' && !empty($ua['is_super_admin']) && $bu && $bu['business_unit_status'] === 'active') {
                $emp = $this->findEmpByUser($uid);
                $eid = ($emp && $emp['employee_status'] === 'active') ? (int)$emp['employee_id'] : null;
                return ['rows' => [['employee_id' => $eid]], 'affected' => 0];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT e.employee_id FROM user_account ua JOIN employee e ON e.user_account_id = ua.user_account_id AND e.employee_id = ?')) {
            [$empId, $unitId, $uid] = [(int)$params[0], (int)$params[1], (int)$params[2]];
            $ua = $this->state['user_account'][$uid] ?? null;
            $emp = $this->state['employee'][$empId] ?? null;
            $bu = $this->state['business_unit'][$unitId] ?? null;
            if (
                $ua && $ua['account_status'] === 'active'
                && $emp && (int)$emp['user_account_id'] === $uid
                && (int)$emp['business_unit_id'] === $unitId
                && $emp['employee_status'] === 'active'
                && $bu && $bu['business_unit_status'] === 'active'
            ) {
                return ['rows' => [['employee_id' => $empId]], 'affected' => 0];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT employee_id FROM employee WHERE employee_id = ? AND business_unit_id = ? FOR UPDATE')) {
            [$empId, $unitId] = [(int)$params[0], (int)$params[1]];
            $emp = $this->state['employee'][$empId] ?? null;
            if ($emp && (int)$emp['business_unit_id'] === $unitId) {
                return ['rows' => [['employee_id' => $empId]], 'affected' => 0];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT employee_id FROM employee WHERE employee_id = ? FOR UPDATE')) {
            $empId = (int)$params[0];
            return ['rows' => isset($this->state['employee'][$empId]) ? [['employee_id' => $empId]] : [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT e.employee_id, e.business_unit_id, e.employee_status, ua.account_status FROM employee e')) {
            $empId = (int)$params[0];
            $emp = $this->state['employee'][$empId] ?? null;
            if (!$emp) {
                return ['rows' => [], 'affected' => 0];
            }
            $ua = $this->state['user_account'][(int)$emp['user_account_id']] ?? null;
            if (!$ua) {
                return ['rows' => [], 'affected' => 0];
            }
            return ['rows' => [[
                'employee_id' => $empId,
                'business_unit_id' => (int)$emp['business_unit_id'],
                'employee_status' => $emp['employee_status'],
                'account_status' => $ua['account_status'],
            ]], 'affected' => 0];
        }

        // ---- ATTENDANCE & REQUEST LOCKING SELECTS ----
        if (str_starts_with($norm, 'SELECT attendance_id') && str_contains($norm, 'FROM employee_attendance WHERE employee_id = ? AND attendance_date = ? FOR UPDATE')) {
            [$empId, $date] = [(int)$params[0], (string)$params[1]];
            foreach ($this->state['employee_attendance'] as $att) {
                if ((int)$att['employee_id'] === $empId && (string)$att['attendance_date'] === $date) {
                    return ['rows' => [$att], 'affected' => 0];
                }
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT request_id, request_status FROM employee_attendance_request WHERE employee_id = ? AND attendance_date = ? FOR UPDATE')) {
            [$empId, $date] = [(int)$params[0], (string)$params[1]];
            foreach ($this->state['employee_attendance_request'] as $req) {
                if ((int)$req['employee_id'] === $empId && (string)$req['attendance_date'] === $date) {
                    return ['rows' => [$req], 'affected' => 0];
                }
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT request_id, employee_id, business_unit_id, attendance_date, request_status, requested_by_user_id, requested_at FROM employee_attendance_request WHERE request_id = ? FOR UPDATE')) {
            $rid = (int)$params[0];
            $req = $this->state['employee_attendance_request'][$rid] ?? null;
            return ['rows' => $req !== null ? [$req] : [], 'affected' => 0];
        }

        // ---- SNAPSHOT & OVERVIEW READ SELECTS ----
        if (str_starts_with($norm, 'SELECT ea.*,') && str_contains($norm, 'WHERE ea.employee_id = ? AND ea.business_unit_id = ? AND ea.attendance_date = ?')) {
            [$empId, $buId, $date] = [(int)$params[0], (int)$params[1], (string)$params[2]];
            foreach ($this->state['employee_attendance'] as $att) {
                if ((int)$att['employee_id'] === $empId && (int)$att['business_unit_id'] === $buId && (string)$att['attendance_date'] === $date) {
                    $att['approved_by_name'] = $this->actorName($att['approved_by_employee_id'], $att['approved_by_user_id']);
                    return ['rows' => [$att], 'affected' => 0];
                }
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ear.*,') && str_contains($norm, 'WHERE ear.employee_id = ? AND ear.business_unit_id = ? AND ear.attendance_date = ?')) {
            [$empId, $buId, $date] = [(int)$params[0], (int)$params[1], (string)$params[2]];
            foreach ($this->state['employee_attendance_request'] as $req) {
                if ((int)$req['employee_id'] === $empId && (int)$req['business_unit_id'] === $buId && (string)$req['attendance_date'] === $date) {
                    $req['decided_by_name'] = $req['decided_by_user_id'] !== null
                        ? $this->actorName($req['decided_by_employee_id'], $req['decided_by_user_id'])
                        : null;
                    return ['rows' => [$req], 'affected' => 0];
                }
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ear.*,') && str_contains($norm, 'WHERE ear.employee_id = ? AND ear.business_unit_id = ? ORDER BY ear.attendance_date DESC')) {
            [$empId, $buId] = [(int)$params[0], (int)$params[1]];
            $out = [];
            foreach ($this->state['employee_attendance_request'] as $req) {
                if ((int)$req['employee_id'] === $empId && (int)$req['business_unit_id'] === $buId) {
                    $req['decided_by_name'] = $req['decided_by_user_id'] !== null
                        ? $this->actorName($req['decided_by_employee_id'], $req['decided_by_user_id'])
                        : null;
                    $out[] = $req;
                }
            }
            usort($out, static fn(array $a, array $b): int => strcmp((string)$b['attendance_date'], (string)$a['attendance_date']) ?: ((int)$b['request_id'] <=> (int)$a['request_id']));
            return ['rows' => array_slice($out, 0, 14), 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ea.*,') && str_contains($norm, 'WHERE ea.employee_id = ? AND ea.business_unit_id = ? ORDER BY ea.attendance_date DESC')) {
            [$empId, $buId] = [(int)$params[0], (int)$params[1]];
            $out = [];
            foreach ($this->state['employee_attendance'] as $att) {
                if ((int)$att['employee_id'] === $empId && (int)$att['business_unit_id'] === $buId) {
                    $att['approved_by_name'] = $this->actorName($att['approved_by_employee_id'], $att['approved_by_user_id']);
                    $out[] = $att;
                }
            }
            usort($out, static fn(array $a, array $b): int => strcmp((string)$b['attendance_date'], (string)$a['attendance_date']) ?: ((int)$b['attendance_id'] <=> (int)$a['attendance_id']));
            return ['rows' => array_slice($out, 0, 14), 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ear.*,') && str_contains($norm, "ear.request_status = 'pending'")) {
            $buId = (int)$params[0];
            $out = [];
            foreach ($this->state['employee_attendance_request'] as $req) {
                if ((int)$req['business_unit_id'] === $buId && $req['request_status'] === 'pending') {
                    $emp = $this->state['employee'][(int)$req['employee_id']];
                    $ua = $this->state['user_account'][(int)$emp['user_account_id']];
                    $out[] = array_merge($req, [
                        'first_name' => $emp['first_name'],
                        'last_name' => $emp['last_name'],
                        'position' => $emp['position'],
                        'employee_status' => $emp['employee_status'],
                        'employee_email' => $ua['email'],
                    ]);
                }
            }
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ear.*,') && str_contains($norm, "ear.request_status IN ('approved', 'rejected')")) {
            $buId = (int)$params[0];
            $out = [];
            foreach ($this->state['employee_attendance_request'] as $req) {
                if ((int)$req['business_unit_id'] === $buId && in_array($req['request_status'], ['approved', 'rejected'], true)) {
                    $emp = $this->state['employee'][(int)$req['employee_id']];
                    $ua = $this->state['user_account'][(int)$emp['user_account_id']];
                    $out[] = array_merge($req, [
                        'first_name' => $emp['first_name'],
                        'last_name' => $emp['last_name'],
                        'position' => $emp['position'],
                        'employee_email' => $ua['email'],
                        'decided_by_name' => $this->actorName($req['decided_by_employee_id'], $req['decided_by_user_id']),
                    ]);
                }
            }
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT e.employee_id, e.user_account_id, e.first_name, e.last_name, e.position,')) {
            [$attDate, $reqDate, $buId] = [(string)$params[0], (string)$params[1], (int)$params[2]];
            $out = [];
            foreach ($this->state['employee'] as $emp) {
                $ua = $this->state['user_account'][(int)$emp['user_account_id']] ?? null;
                if (
                    !$ua || $ua['account_status'] !== 'active' || !empty($ua['is_super_admin'])
                    || (int)$emp['business_unit_id'] !== $buId || $emp['employee_status'] !== 'active'
                ) {
                    continue;
                }
                $att = null;
                foreach ($this->state['employee_attendance'] as $a) {
                    if ((int)$a['employee_id'] === (int)$emp['employee_id'] && (int)$a['business_unit_id'] === $buId && (string)$a['attendance_date'] === $attDate) {
                        $att = $a;
                        break;
                    }
                }
                $req = null;
                foreach ($this->state['employee_attendance_request'] as $r) {
                    if ((int)$r['employee_id'] === (int)$emp['employee_id'] && (int)$r['business_unit_id'] === $buId && (string)$r['attendance_date'] === $reqDate) {
                        $req = $r;
                        break;
                    }
                }
                $out[] = [
                    'employee_id' => (int)$emp['employee_id'],
                    'user_account_id' => (int)$emp['user_account_id'],
                    'first_name' => $emp['first_name'],
                    'last_name' => $emp['last_name'],
                    'position' => $emp['position'],
                    'employee_email' => $ua['email'],
                    'attendance_id' => $att['attendance_id'] ?? null,
                    'attendance_status' => $att['attendance_status'] ?? null,
                    'source' => $att['source'] ?? null,
                    'checked_in_at' => $att['checked_in_at'] ?? null,
                    'today_request_id' => $req['request_id'] ?? null,
                    'today_request_status' => $req['request_status'] ?? null,
                ];
            }
            return ['rows' => $out, 'affected' => 0];
        }

        // ---- INSERTS ----
        if (str_starts_with($norm, 'INSERT INTO employee_attendance_request')) {
            [$empId, $buId, $date, $reqUid, $reqAt, $note] = [
                (int)$params[0], (int)$params[1], (string)$params[2], (int)$params[3], (string)$params[4], $params[5]
            ];
            foreach ($this->state['employee_attendance_request'] as $r) {
                if ((int)$r['employee_id'] === $empId && (string)$r['attendance_date'] === $date) {
                    $e = new PDOException('Duplicate entry for key uk_ear_emp_date', 23000);
                    $e->errorInfo = ['23000', 1062, $e->getMessage()];
                    throw $e;
                }
            }
            $id = ++$this->state['seq']['request'];
            $this->lastId = $id;
            $this->state['employee_attendance_request'][$id] = [
                'request_id' => $id,
                'employee_id' => $empId,
                'business_unit_id' => $buId,
                'attendance_date' => $date,
                'request_status' => 'pending',
                'requested_by_user_id' => $reqUid,
                'requested_at' => $reqAt,
                'request_note' => $note,
                'decided_by_user_id' => null,
                'decided_by_employee_id' => null,
                'decided_at' => null,
                'decision_note' => null,
            ];
            return ['rows' => [], 'affected' => 1];
        }

        if (str_starts_with($norm, 'INSERT INTO employee_attendance')) {
            $isSelf = str_contains($norm, "'manager_self_confirm'");
            if ($isSelf) {
                [$empId, $buId, $date, $checkedInAt, $appUid, $appEmpId] = [
                    (int)$params[0], (int)$params[1], (string)$params[2], (string)$params[3], (int)$params[4], (int)$params[5]
                ];
                $source = 'manager_self_confirm';
                $reqId = null;
            } else {
                [$empId, $buId, $date, $reqId, $checkedInAt, $appUid, $appEmpId] = [
                    (int)$params[0], (int)$params[1], (string)$params[2], (int)$params[3], (string)$params[4], (int)$params[5],
                    $params[6] !== null ? (int)$params[6] : null
                ];
                $source = 'manager_approved';
            }

            foreach ($this->state['employee_attendance'] as $a) {
                if ((int)$a['employee_id'] === $empId && (string)$a['attendance_date'] === $date) {
                    $e = new PDOException('Duplicate entry for key uk_ea_emp_date', 23000);
                    $e->errorInfo = ['23000', 1062, $e->getMessage()];
                    throw $e;
                }
                if ($reqId !== null && (int)($a['request_id'] ?? 0) === $reqId) {
                    $e = new PDOException('Duplicate entry for key uk_ea_request', 23000);
                    $e->errorInfo = ['23000', 1062, $e->getMessage()];
                    throw $e;
                }
            }

            $id = ++$this->state['seq']['attendance'];
            $this->lastId = $id;
            $this->state['employee_attendance'][$id] = [
                'attendance_id' => $id,
                'employee_id' => $empId,
                'business_unit_id' => $buId,
                'attendance_date' => $date,
                'attendance_status' => 'free',
                'source' => $source,
                'request_id' => $reqId,
                'checked_in_at' => $checkedInAt,
                'approved_by_user_id' => $appUid,
                'approved_by_employee_id' => $appEmpId,
            ];
            return ['rows' => [], 'affected' => 1];
        }

        if (str_starts_with($norm, 'INSERT INTO audit_log')) {
            $id = ++$this->state['seq']['audit'];
            $this->lastId = $id;
            $this->state['audit_log'][$id] = [
                'audit_log_id' => $id,
                'actor_user_id' => $params[0],
                'business_unit_id' => $params[1],
                'action_code' => $params[2],
                'target_type' => $params[3],
                'target_id' => $params[4],
                'affected_employee_id' => $params[5],
                'summary' => $params[6],
                'old_value' => $params[7],
                'new_value' => $params[8],
            ];
            return ['rows' => [], 'affected' => 1];
        }

        // ---- UPDATES ----
        if ($this->overrideAffected !== null) {
            $forced = ($this->overrideAffected)($norm, $params, $this);
            if ($forced !== null) {
                return ['rows' => [], 'affected' => $forced];
            }
        }

        if (str_starts_with($norm, 'UPDATE employee_attendance_request SET request_status = ?')) {
            [$decision, $decUid, $decEmpId, $decAt, $note, $rid, $buId] = [
                (string)$params[0], (int)$params[1], $params[2] !== null ? (int)$params[2] : null,
                (string)$params[3], $params[4], (int)$params[5], (int)$params[6]
            ];
            $r = &$this->state['employee_attendance_request'][$rid];
            if ($r && (int)$r['business_unit_id'] === $buId && $r['request_status'] === 'pending') {
                $r['request_status'] = $decision;
                $r['decided_by_user_id'] = $decUid;
                $r['decided_by_employee_id'] = $decEmpId;
                $r['decided_at'] = $decAt;
                $r['decision_note'] = $note;
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        throw new RuntimeException('Unhandled SQL in AttendanceFakePdo: ' . $norm);
    }

    private function actorName(?int $empId, ?int $uid): string
    {
        if ($empId !== null && isset($this->state['employee'][$empId])) {
            $e = $this->state['employee'][$empId];
            return $e['first_name'] . ' ' . $e['last_name'];
        }
        return (string)($this->state['user_account'][(int)$uid]['email'] ?? 'Manager');
    }
}

function buildAttendanceDb(): AttendanceFakePdo
{
    $db = new AttendanceFakePdo();
    $db->state['business_unit'] = [
        1 => ['business_unit_id' => 1, 'business_unit_name' => 'Pet Store', 'business_unit_status' => 'active'],
        2 => ['business_unit_id' => 2, 'business_unit_name' => 'Veterinary Clinic', 'business_unit_status' => 'active'],
    ];
    $db->state['business_settings'] = [
        1 => ['business_unit_id' => 1, 'timezone' => 'Asia/Manila'],
        2 => ['business_unit_id' => 2, 'timezone' => 'Asia/Manila'],
    ];
    // Mon (1)..Sat (6) open 08:00-18:00; Sun (7) closed
    for ($bu = 1; $bu <= 2; $bu++) {
        for ($d = 1; $d <= 7; $d++) {
            $db->state['operating_hours']["{$bu}:{$d}"] = [
                'is_open' => $d === 7 ? 0 : 1,
                'open_time' => $d === 7 ? null : '08:00:00',
                'close_time' => $d === 7 ? null : '18:00:00',
                'day_name' => \App\Models\AppointmentScheduleValidator::DAY_NAMES[$d],
            ];
        }
    }

    $db->state['user_account'] = [
        1 => ['user_account_id' => 1, 'email' => 'emp1@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        2 => ['user_account_id' => 2, 'email' => 'emp2@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        3 => ['user_account_id' => 3, 'email' => 'bm1@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        4 => ['user_account_id' => 4, 'email' => 'bm2@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        5 => ['user_account_id' => 5, 'email' => 'super@test.local', 'account_status' => 'active', 'is_super_admin' => 1],
        6 => ['user_account_id' => 6, 'email' => 'inv1@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        7 => ['user_account_id' => 7, 'email' => 'inactive_emp@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        8 => ['user_account_id' => 8, 'email' => 'disabled_acct@test.local', 'account_status' => 'inactive', 'is_super_admin' => 0],
        9 => ['user_account_id' => 9, 'email' => 'emp_u2@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
    ];
    $db->state['employee'] = [
        101 => ['employee_id' => 101, 'user_account_id' => 1, 'business_unit_id' => 1, 'first_name' => 'Ana', 'last_name' => 'Staff', 'position' => 'Pet Store Receptionist', 'employee_status' => 'active'],
        102 => ['employee_id' => 102, 'user_account_id' => 2, 'business_unit_id' => 1, 'first_name' => 'Ben', 'last_name' => 'Courier', 'position' => 'Delivery Personnel', 'employee_status' => 'active'],
        103 => ['employee_id' => 103, 'user_account_id' => 3, 'business_unit_id' => 1, 'first_name' => 'Cara', 'last_name' => 'Manager', 'position' => 'Business Manager', 'employee_status' => 'active'],
        104 => ['employee_id' => 104, 'user_account_id' => 4, 'business_unit_id' => 2, 'first_name' => 'Dan', 'last_name' => 'VetBM', 'position' => 'Business Manager', 'employee_status' => 'active'],
        106 => ['employee_id' => 106, 'user_account_id' => 6, 'business_unit_id' => 1, 'first_name' => 'Eve', 'last_name' => 'Stock', 'position' => 'Inventory Manager', 'employee_status' => 'active'],
        107 => ['employee_id' => 107, 'user_account_id' => 7, 'business_unit_id' => 1, 'first_name' => 'Fay', 'last_name' => 'Inactive', 'position' => 'Delivery Personnel', 'employee_status' => 'inactive'],
        108 => ['employee_id' => 108, 'user_account_id' => 8, 'business_unit_id' => 1, 'first_name' => 'Gus', 'last_name' => 'Disabled', 'position' => 'Delivery Personnel', 'employee_status' => 'active'],
        109 => ['employee_id' => 109, 'user_account_id' => 9, 'business_unit_id' => 2, 'first_name' => 'Hana', 'last_name' => 'VetNurse', 'position' => 'Veterinary Nurse', 'employee_status' => 'active'],
    ];
    $db->state['account_role'] = [
        ['user_account_id' => 1, 'business_unit_id' => 1, 'role_name' => 'RECEPTIONIST'],
        ['user_account_id' => 2, 'business_unit_id' => 1, 'role_name' => 'DELIVERY_PERSONNEL'],
        ['user_account_id' => 3, 'business_unit_id' => 1, 'role_name' => 'BUSINESS_MANAGER'],
        ['user_account_id' => 4, 'business_unit_id' => 2, 'role_name' => 'BUSINESS_MANAGER'],
        ['user_account_id' => 6, 'business_unit_id' => 1, 'role_name' => 'INVENTORY_MANAGER'],
        ['user_account_id' => 9, 'business_unit_id' => 2, 'role_name' => 'VETERINARIAN'],
    ];
    return $db;
}

// 2026-06-15 is Monday (open 08:00-18:00 Manila = 00:00-10:00 UTC)
$mon09Manila = new DateTimeImmutable('2026-06-15 01:00:00', new DateTimeZone('UTC')); // Mon 09:00 Manila
$mon08Manila = new DateTimeImmutable('2026-06-15 00:00:00', new DateTimeZone('UTC')); // Mon 08:00 Manila (exact open)
$mon18Manila = new DateTimeImmutable('2026-06-15 10:00:00', new DateTimeZone('UTC')); // Mon 18:00 Manila (exact close)
$mon07Manila = new DateTimeImmutable('2026-06-14 23:00:00', new DateTimeZone('UTC')); // Mon 07:00 Manila (before open)
$mon19Manila = new DateTimeImmutable('2026-06-15 11:00:00', new DateTimeZone('UTC')); // Mon 19:00 Manila (after close)
$sun10Manila = new DateTimeImmutable('2026-06-14 02:00:00', new DateTimeZone('UTC')); // Sun 10:00 Manila (closed day)
$tue09Manila = new DateTimeImmutable('2026-06-16 01:00:00', new DateTimeZone('UTC')); // Tue 09:00 Manila (next business day)

// 1. Existing employee with no attendance history shows Not Checked-in
$db = buildAttendanceDb();
$svc = new EmployeeAttendanceService($db);
$initSnap = $svc->getEmployeeAttendanceSnapshot(101, 1, $mon09Manila);
check(
    'Existing employee with no attendance history starts as Not Checked-in and can submit during operating hours',
    $initSnap['current_status'] === EmployeeAttendanceService::STATUS_NOT_CHECKED_IN
        && $initSnap['current_status_label'] === 'Not Checked-in'
        && $initSnap['today_attendance'] === null
        && $initSnap['today_request'] === null
        && $initSnap['can_submit_today'] === true
        && $initSnap['business_date'] === '2026-06-15'
);

// 2. Request submission leaves status Not Checked-in and blocks duplicates
$req1 = $svc->submitCheckInRequest(101, 1, 1, 'Ready for morning shift', $mon09Manila);
$pendingSnap = $svc->getEmployeeAttendanceSnapshot(101, 1, $mon09Manila);
check(
    'Submitted request stays pending, does NOT create attendance record, leaves status Not Checked-in, and blocks duplicates',
    $req1['request_status'] === 'pending'
        && $req1['attendance_date'] === '2026-06-15'
        && $req1['attendance_status'] === EmployeeAttendanceService::STATUS_NOT_CHECKED_IN
        && count($db->state['employee_attendance']) === 0
        && $pendingSnap['current_status'] === EmployeeAttendanceService::STATUS_NOT_CHECKED_IN
        && $pendingSnap['can_submit_today'] === false
        && expectCode(fn() => $svc->submitCheckInRequest(101, 1, 1, 'Dup', $mon09Manila), EmployeeAttendanceService::ERR_CONFLICT)
        && end($db->state['audit_log'])['action_code'] === 'attendance.request_submitted'
);

// 3. Unauthorized roles and cross-unit managers cannot approve or reject
check(
    'Unauthorized roles (Receptionist, Courier, Inventory Manager) and Unit 2 BM cannot approve or reject Unit 1 request',
    expectCode(fn() => $svc->approveRequest($req1['request_id'], 1, 2, null, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN)
        && expectCode(fn() => $svc->approveRequest($req1['request_id'], 1, 6, null, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN)
        && expectCode(fn() => $svc->approveRequest($req1['request_id'], 1, 4, null, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN)
        && expectCode(fn() => $svc->approveRequest($req1['request_id'], 2, 4, null, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN)
        && expectCode(fn() => $svc->rejectRequest($req1['request_id'], 1, 4, 'Cross-unit', $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN)
        && expectCode(fn() => $svc->approveRequest($req1['request_id'], 1, 1, null, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN)
);

// 4. Same-unit Business Manager approval creates Free daily attendance record; repeated decision blocked
$app1 = $svc->approveRequest($req1['request_id'], 1, 3, 'Welcome in', $mon09Manila);
$afterAppSnap = $svc->getEmployeeAttendanceSnapshot(101, 1, $mon09Manila);
check(
    'Same-unit Business Manager approves request -> status becomes Free, history recorded, repeated decision blocked',
    $app1['request_status'] === 'approved'
        && $app1['attendance_status'] === EmployeeAttendanceService::STATUS_FREE
        && $app1['attendance_id'] !== null
        && $afterAppSnap['current_status'] === EmployeeAttendanceService::STATUS_FREE
        && $afterAppSnap['current_status_label'] === 'Free'
        && $afterAppSnap['today_attendance']['source'] === 'manager_approved'
        && (int)$afterAppSnap['today_attendance']['request_id'] === $req1['request_id']
        && expectCode(fn() => $svc->approveRequest($req1['request_id'], 1, 3, null, $mon09Manila), EmployeeAttendanceService::ERR_CONFLICT)
        && expectCode(fn() => $svc->rejectRequest($req1['request_id'], 1, 3, null, $mon09Manila), EmployeeAttendanceService::ERR_CONFLICT)
        && expectCode(fn() => $svc->submitCheckInRequest(101, 1, 1, null, $mon09Manila), EmployeeAttendanceService::ERR_CONFLICT)
        && end($db->state['audit_log'])['action_code'] === 'attendance.request_approved'
);

// 5. Rejection preserves history, keeps Not Checked-in, blocks same-day re-submission (Policy A1), and Super Admin can decide (Policy A3)
$req2 = $svc->submitCheckInRequest(102, 2, 1, 'Late arrival', $mon09Manila);
$rej2 = $svc->rejectRequest($req2['request_id'], 1, 5, 'Shift not scheduled today', $mon09Manila); // Super Admin (uid 5)
$afterRejSnap = $svc->getEmployeeAttendanceSnapshot(102, 1, $mon09Manila);
check(
    'Super Admin rejection preserves decision history, leaves status Not Checked-in, and blocks same-day re-submission',
    $rej2['request_status'] === 'rejected'
        && $rej2['attendance_id'] === null
        && $rej2['attendance_status'] === EmployeeAttendanceService::STATUS_NOT_CHECKED_IN
        && $afterRejSnap['current_status'] === EmployeeAttendanceService::STATUS_NOT_CHECKED_IN
        && $afterRejSnap['today_request']['decision_note'] === 'Shift not scheduled today'
        && $afterRejSnap['can_submit_today'] === false
        && expectCode(fn() => $svc->submitCheckInRequest(102, 2, 1, 'Retry same day', $mon09Manila), EmployeeAttendanceService::ERR_CONFLICT)
        && end($db->state['audit_log'])['action_code'] === 'attendance.request_rejected'
);

// 6. Business Manager self-approval blocked on ordinary endpoint; dedicated self-confirm succeeds exclusively for own unit (Policy A4)
$dbBm = buildAttendanceDb();
$svcBm = new EmployeeAttendanceService($dbBm);
$bmReq = $svcBm->submitCheckInRequest(103, 3, 1, 'BM submitted request', $mon09Manila);
check(
    'Business Manager cannot approve or reject their own request via ordinary approval endpoint, nor override it via self-confirm',
    expectCode(fn() => $svcBm->approveRequest($bmReq['request_id'], 1, 3, null, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN)
        && expectCode(fn() => $svcBm->rejectRequest($bmReq['request_id'], 1, 3, null, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN)
        && expectCode(fn() => $svcBm->confirmManagerOwnAttendance(1, 3, $mon09Manila), EmployeeAttendanceService::ERR_CONFLICT)
);

$dbBmSelf = buildAttendanceDb();
$svcBmSelf = new EmployeeAttendanceService($dbBmSelf);
$selfRes = $svcBmSelf->confirmManagerOwnAttendance(1, 3, $mon09Manila);
check(
    'Dedicated Business Manager self-confirmation sets own status to Free, blocks duplicate/cross-unit/non-BM/Super-Admin without unit BM role',
    $selfRes['attendance_status'] === EmployeeAttendanceService::STATUS_FREE
        && $selfRes['source'] === EmployeeAttendanceService::SOURCE_MANAGER_SELF_CONFIRM
        && (int)$selfRes['employee_id'] === 103
        && expectCode(fn() => $svcBmSelf->confirmManagerOwnAttendance(1, 3, $mon09Manila), EmployeeAttendanceService::ERR_CONFLICT)
        && expectCode(fn() => $svcBmSelf->confirmManagerOwnAttendance(1, 4, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN) // Unit 2 BM on Unit 1
        && expectCode(fn() => $svcBmSelf->confirmManagerOwnAttendance(2, 3, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN) // Unit 1 BM on Unit 2
        && expectCode(fn() => $svcBmSelf->confirmManagerOwnAttendance(1, 1, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN) // Receptionist
        && expectCode(fn() => $svcBmSelf->confirmManagerOwnAttendance(1, 5, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN) // Super Admin without unit BM
        && end($dbBmSelf->state['audit_log'])['action_code'] === 'attendance.manager_self_confirmed'
);

// 7. Operating hours, closed days, exact boundaries, and missing/invalid settings fail closed (Policy A2)
$dbOh = buildAttendanceDb();
$svcOh = new EmployeeAttendanceService($dbOh);
check(
    'Outside operating hours (before open / after close) and closed day (Sunday) block request submission & self-confirm',
    expectCode(fn() => $svcOh->submitCheckInRequest(101, 1, 1, null, $mon07Manila), EmployeeAttendanceService::ERR_UNPROCESSABLE)
        && expectCode(fn() => $svcOh->submitCheckInRequest(101, 1, 1, null, $mon19Manila), EmployeeAttendanceService::ERR_UNPROCESSABLE)
        && expectCode(fn() => $svcOh->submitCheckInRequest(101, 1, 1, null, $sun10Manila), EmployeeAttendanceService::ERR_UNPROCESSABLE)
        && expectCode(fn() => $svcOh->confirmManagerOwnAttendance(1, 3, $mon19Manila), EmployeeAttendanceService::ERR_UNPROCESSABLE)
        && expectCode(fn() => $svcOh->confirmManagerOwnAttendance(1, 3, $sun10Manila), EmployeeAttendanceService::ERR_UNPROCESSABLE)
);

// Exact open (08:00) and exact close (18:00) succeed; manager decision outside operating hours blocked
$exactOpenReq = $svcOh->submitCheckInRequest(101, 1, 1, null, $mon08Manila);
$decisionOutsideBlocked = expectCode(fn() => $svcOh->approveRequest($exactOpenReq['request_id'], 1, 3, null, $mon19Manila), EmployeeAttendanceService::ERR_UNPROCESSABLE);
$exactCloseApp = $svcOh->approveRequest($exactOpenReq['request_id'], 1, 3, null, $mon18Manila);
check(
    'Exact open/close boundaries permitted; manager approval outside operating hours rejected',
    $exactOpenReq['request_status'] === 'pending'
        && $decisionOutsideBlocked
        && $exactCloseApp['request_status'] === 'approved'
);

// Missing timezone, invalid timezone, missing operating_hours row, invalid close <= open all fail closed
$dbCfg = buildAttendanceDb();
$svcCfg = new EmployeeAttendanceService($dbCfg);
unset($dbCfg->state['business_settings'][1]);
$missTzBlocked = expectCode(fn() => $svcCfg->submitCheckInRequest(101, 1, 1, null, $mon09Manila), EmployeeAttendanceService::ERR_UNPROCESSABLE);
$dbCfg->state['business_settings'][1] = ['business_unit_id' => 1, 'timezone' => 'Invalid/Timezone'];
$badTzBlocked = expectCode(fn() => $svcCfg->submitCheckInRequest(101, 1, 1, null, $mon09Manila), EmployeeAttendanceService::ERR_UNPROCESSABLE);
$dbCfg->state['business_settings'][1] = ['business_unit_id' => 1, 'timezone' => 'Asia/Manila'];
unset($dbCfg->state['operating_hours']['1:1']);
$missOhBlocked = expectCode(fn() => $svcCfg->submitCheckInRequest(101, 1, 1, null, $mon09Manila), EmployeeAttendanceService::ERR_UNPROCESSABLE);
$dbCfg->state['operating_hours']['1:1'] = ['is_open' => 1, 'open_time' => '18:00:00', 'close_time' => '08:00:00', 'day_name' => 'Monday'];
$badRangeBlocked = expectCode(fn() => $svcCfg->submitCheckInRequest(101, 1, 1, null, $mon09Manila), EmployeeAttendanceService::ERR_UNPROCESSABLE);
check(
    'Missing/invalid timezone, missing operating hours, and invalid open/close range all fail closed',
    $missTzBlocked && $badTzBlocked && $missOhBlocked && $badRangeBlocked
);

// 8. Same-business-day enforcement & business timezone midnight boundary (UTC vs Asia/Manila)
$dbDay = buildAttendanceDb();
$svcDay = new EmployeeAttendanceService($dbDay);
$monReq = $svcDay->submitCheckInRequest(101, 1, 1, 'Monday check-in', $mon09Manila);
// Next business day (Tuesday) manager cannot approve or reject Monday's pending request
$staleAppBlocked = expectCode(fn() => $svcDay->approveRequest($monReq['request_id'], 1, 3, null, $tue09Manila), EmployeeAttendanceService::ERR_CONFLICT);
$staleRejBlocked = expectCode(fn() => $svcDay->rejectRequest($monReq['request_id'], 1, 3, null, $tue09Manila), EmployeeAttendanceService::ERR_CONFLICT);
// Employee CAN submit a fresh request on Tuesday while Monday's unapproved request stays preserved in history
$tueReq = $svcDay->submitCheckInRequest(101, 1, 1, 'Tuesday check-in', $tue09Manila);
// Verify UTC vs Asia/Manila date derivation (2026-06-15 16:30 UTC = 2026-06-16 00:30 Asia/Manila!)
$winMidnight = EmployeeAttendanceService::resolveBusinessUnitWindow($dbDay, 1, new DateTimeImmutable('2026-06-15 16:30:00', new DateTimeZone('UTC')));
check(
    'Same-business-day rule blocks next-day decision, preserves prior pending request, allows fresh next-day request, and derives date in unit timezone',
    $staleAppBlocked
        && $staleRejBlocked
        && $tueReq['attendance_date'] === '2026-06-16'
        && count($dbDay->state['employee_attendance_request']) === 2
        && $dbDay->state['employee_attendance_request'][$monReq['request_id']]['request_status'] === 'pending'
        && $winMidnight['business_date'] === '2026-06-16'
        && $winMidnight['rule'] === 'outside_operating_hours'
);

// 9. Inactive employee, disabled account, and cross-unit employee rejected
$dbInact = buildAttendanceDb();
$svcInact = new EmployeeAttendanceService($dbInact);
$inactEmpBlocked = expectCode(fn() => $svcInact->submitCheckInRequest(107, 7, 1, null, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN);
$disAcctBlocked = expectCode(fn() => $svcInact->submitCheckInRequest(108, 8, 1, null, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN);
$crossUnitSubBlocked = expectCode(fn() => $svcInact->submitCheckInRequest(109, 9, 1, null, $mon09Manila), EmployeeAttendanceService::ERR_FORBIDDEN);
$subThenDeact = $svcInact->submitCheckInRequest(101, 1, 1, null, $mon09Manila);
$dbInact->state['employee'][101]['employee_status'] = 'inactive';
$deactApproveBlocked = expectCode(fn() => $svcInact->approveRequest($subThenDeact['request_id'], 1, 3, null, $mon09Manila), EmployeeAttendanceService::ERR_CONFLICT);
check(
    'Inactive employee, disabled account, cross-unit employee, and deactivated-after-request employee are all blocked',
    $inactEmpBlocked && $disAcctBlocked && $crossUnitSubBlocked && $deactApproveBlocked
);

// 10. Concurrency guard & transaction rollback leave zero partial state
$dbRace = buildAttendanceDb();
$svcRace = new EmployeeAttendanceService($dbRace);
$raceReq = $svcRace->submitCheckInRequest(101, 1, 1, null, $mon09Manila);
$raceSnap = $dbRace->snapshot();
$dbRace->overrideAffected = static fn(string $sql): ?int => str_starts_with($sql, 'UPDATE employee_attendance_request') ? 0 : null;
$raceBlocked = expectCode(fn() => $svcRace->approveRequest($raceReq['request_id'], 1, 3, null, $mon09Manila), EmployeeAttendanceService::ERR_CONFLICT);
$dbRace->overrideAffected = null;

$dbRb = buildAttendanceDb();
$svcRb = new EmployeeAttendanceService($dbRb);
$rbReq = $svcRb->submitCheckInRequest(101, 1, 1, null, $mon09Manila);
$rbSnap = $dbRb->snapshot();
$dbRb->beforeSql = static function (string $sql): void {
    if (str_starts_with($sql, 'INSERT INTO employee_attendance (')) {
        throw new PDOException('Simulated mid-transaction crash during attendance insert');
    }
};
$rbCaught = false;
try {
    $svcRb->approveRequest($rbReq['request_id'], 1, 3, null, $mon09Manila);
} catch (PDOException) {
    $rbCaught = true;
}
$dbRb->beforeSql = null;
check(
    'Concurrent decision (rowCount === 0) and mid-transaction approval fault both roll back with zero partial state',
    $raceBlocked && $dbRace->state === $raceSnap && $rbCaught && !$dbRb->inTransaction() && $dbRb->state === $rbSnap
);

// 11. Unit overview & view rendering
$overview = $svc->getUnitAttendanceOverview(1, $mon09Manila);
check(
    'Unit overview returns active roster with derived Free and Not Checked-in statuses and preserved decision history',
    $overview['business_date'] === '2026-06-15'
        && count($overview['roster']) === 4 // 101, 102, 103, 106 (active non-super unit 1)
        && count($overview['recent_decided']) === 2
);

if (!function_exists('e')) {
    function e(mixed $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
$_SESSION['csrf_token'] = 'att_test_csrf';

$renderView = static function (string $relPath, array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__) . '/app/Views/' . $relPath;
    return (string)ob_get_clean();
};

$staffHtml = $renderView('staff/attendance.php', [
    'emp' => ['business_unit_name' => 'Pet Store'],
    'snapshot' => $initSnap,
    'isUnitBusinessManager' => false,
]);
$mgrBmHtml = $renderView('manager/attendance.php', [
    'unitId' => 1,
    'unitName' => 'Pet Store',
    'activeTab' => 'attendance',
    'isSuper' => false,
    'actorUid' => 3,
    'actorEmployeeId' => 103,
    'overview' => $overview,
    'canSelfConfirm' => true,
    'managerOwnSnapshot' => $svc->getEmployeeAttendanceSnapshot(103, 1, $mon09Manila),
]);
$mgrSuperHtml = $renderView('manager/attendance.php', [
    'unitId' => 1,
    'unitName' => 'Pet Store',
    'activeTab' => 'attendance',
    'isSuper' => true,
    'actorUid' => 5,
    'actorEmployeeId' => 0,
    'overview' => $overview,
    'canSelfConfirm' => false,
    'managerOwnSnapshot' => null,
]);
check(
    'Staff and Manager attendance views render status badges, CSRF forms, and gate BM self-confirm away from non-BM Super Admin',
    str_contains($staffHtml, 'Not Checked-in')
        && str_contains($staffHtml, 'action="/staff/attendance/request"')
        && str_contains($staffHtml, 'name="csrf_token"')
        && str_contains($mgrBmHtml, 'Confirm My Attendance (Free)')
        && str_contains($mgrBmHtml, 'action="/manager/attendance/self-confirm"')
        && !str_contains($mgrSuperHtml, 'Confirm My Attendance (Free)')
);

// 12. Migration 041 & route verification
$mig041 = (string)file_get_contents(dirname(__DIR__) . '/database/migrations/041_employee_attendance_foundation.sql');
$mig041Down = (string)file_get_contents(dirname(__DIR__) . '/database/migrations/down/041_employee_attendance_foundation.down.sql');
$routesSrc = (string)file_get_contents(dirname(__DIR__) . '/public/index.php');
check(
    'Migration 041 defines separated request & attendance tables with uniqueness/CHECK/FK constraints and routes are registered',
    str_contains($mig041, 'CREATE TABLE IF NOT EXISTS employee_attendance_request')
        && str_contains($mig041, 'CREATE TABLE IF NOT EXISTS employee_attendance')
        && str_contains($mig041, 'UNIQUE KEY uk_ear_emp_date (employee_id, attendance_date)')
        && str_contains($mig041, 'UNIQUE KEY uk_ea_emp_date (employee_id, attendance_date)')
        && str_contains($mig041, 'chk_ea_source_request')
        && str_contains($mig041Down, 'DROP TABLE IF EXISTS employee_attendance;')
        && str_contains($routesSrc, "'/staff/attendance', 'AttendanceController', 'myAttendance'")
        && str_contains($routesSrc, "'/manager/attendance/requests/{id}/approve', 'AttendanceController', 'approveRequest'")
        && str_contains($routesSrc, "'/manager/attendance/self-confirm', 'AttendanceController', 'confirmOwnAttendance'")
);

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
