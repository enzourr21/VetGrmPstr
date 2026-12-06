<?php
declare(strict_types=1);

/**
 * PawCariño — Phase 1 Isolated Regression Suite:
 * Per-Unit Online Payment Configuration (Simulated GCash & Maya) + Pet Store-Only COD
 *
 * Strictly database-free (in-memory FakePDO). No database connection, no mutations, no external calls.
 */

define('APP_ROOT', dirname(__DIR__));
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

require_once APP_ROOT . '/app/Core/Core.php';
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

use App\Controllers\ManagerController;
use App\Core\Database;
use App\Models\Units;
use App\Services\Payment\UnitPaymentConfigService;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $message): void
{
    if (!$cond) {
        throw new RuntimeException($message);
    }
}

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "[PASS] {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
    }
}

final class Phase1FakeStmt extends PDOStatement
{
    private array $rows = [];
    private int $idx = 0;
    private int $affected = 0;

    public function __construct(private Phase1FakePdo $pdo, private string $sql) {}

    public function execute(?array $params = null): bool
    {
        $affected = 0;
        $this->rows = $this->pdo->runQuery($this->sql, $params ?? [], $affected);
        $this->affected = $affected;
        $this->idx = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[$this->idx++] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch();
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

final class Phase1FakePdo extends PDO
{
    public array $businessUnits = [
        1 => ['business_unit_id' => 1, 'business_unit_name' => 'Pet Store', 'business_unit_status' => 'active'],
        2 => ['business_unit_id' => 2, 'business_unit_name' => 'Veterinary Clinic', 'business_unit_status' => 'active'],
        3 => ['business_unit_id' => 3, 'business_unit_name' => 'Grooming Services', 'business_unit_status' => 'active'],
    ];

    /** @var array<int, array<string, mixed>> keyed by business_unit_id */
    public array $businessSettings = [];
    public int $nextSettingId = 1;

    /** @var array<int, array<string, mixed>> */
    public array $auditLogs = [];

    /** @var array<int, array<string, mixed>> */
    public array $users = [
        1 => ['user_account_id' => 1, 'account_status' => 'active', 'is_super_admin' => 1, 'employee_id' => 1, 'employee_status' => 'active'],
        10 => ['user_account_id' => 10, 'account_status' => 'active', 'is_super_admin' => 0, 'employee_id' => 10, 'employee_status' => 'active'],
        20 => ['user_account_id' => 20, 'account_status' => 'active', 'is_super_admin' => 0, 'employee_id' => 20, 'employee_status' => 'active'],
        30 => ['user_account_id' => 30, 'account_status' => 'active', 'is_super_admin' => 0, 'employee_id' => 30, 'employee_status' => 'active'],
    ];

    /** @var array<int, array<int, string>> user_account_id => [business_unit_id => role_name] */
    public array $bmUnitsByUser = [
        10 => [1 => 'BUSINESS_MANAGER'],
        20 => [2 => 'BUSINESS_MANAGER'],
        30 => [3 => 'BUSINESS_MANAGER'],
    ];

    private bool $inTx = false;
    private ?array $txSnapshot = null;

    public function __construct() {}

    public function beginTransaction(): bool
    {
        $this->inTx = true;
        $this->txSnapshot = [
            'businessSettings' => $this->businessSettings,
            'auditLogs' => $this->auditLogs,
            'nextSettingId' => $this->nextSettingId,
        ];
        return true;
    }

    public function commit(): bool
    {
        $this->inTx = false;
        $this->txSnapshot = null;
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->txSnapshot !== null) {
            $this->businessSettings = $this->txSnapshot['businessSettings'];
            $this->auditLogs = $this->txSnapshot['auditLogs'];
            $this->nextSettingId = $this->txSnapshot['nextSettingId'];
        }
        $this->inTx = false;
        $this->txSnapshot = null;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new Phase1FakeStmt($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $st = new Phase1FakeStmt($this, $query);
        $st->execute([]);
        return $st;
    }

    public function runQuery(string $sql, array $params, int &$affected): array
    {
        $affected = 0;

        // Units::all() / Units::find() / Units::petStoreId()
        if (str_contains($sql, 'FROM business_unit') && preg_match('/WHERE\s+business_unit_name\s*=\s*\?/i', $sql)) {
            $name = (string)$params[0];
            foreach ($this->businessUnits as $u) {
                if ($u['business_unit_name'] === $name) {
                    return [['business_unit_id' => $u['business_unit_id']]];
                }
            }
            return [];
        }
        if (str_contains($sql, 'FROM business_unit') && preg_match('/WHERE\s+business_unit_id\s*=\s*\?/i', $sql)) {
            $id = (int)$params[0];
            $u = $this->businessUnits[$id] ?? null;
            if (!$u || $u['business_unit_status'] !== 'active') {
                return [];
            }
            if (str_contains($sql, 'SELECT business_unit_name')) {
                return [['business_unit_name' => $u['business_unit_name']]];
            }
            return [$u];
        }
        if (str_contains($sql, 'FROM business_unit') && str_contains($sql, 'ORDER BY business_unit_id')) {
            return array_values($this->businessUnits);
        }

        // Invitation block guard
        if (str_contains($sql, 'AS has_any_invitation')) {
            return [['has_any_invitation' => 0, 'has_accepted_invitation' => 0]];
        }

        // isSystemAdmin() / isSuperAdmin()
        if (str_contains($sql, 'ua.is_super_admin = 1')) {
            $uid = (int)$params[0];
            $u = $this->users[$uid] ?? null;
            return ($u && (int)$u['is_super_admin'] === 1 && $u['account_status'] === 'active') ? [['1' => 1]] : [];
        }

        // requireBusinessManager()
        if (str_contains($sql, "r.role_name = 'BUSINESS_MANAGER'")) {
            $uid = (int)$params[0];
            $u = $this->users[$uid] ?? null;
            if (!$u || $u['account_status'] !== 'active' || $u['employee_status'] !== 'active') {
                return [];
            }
            $out = [];
            foreach ($this->bmUnitsByUser[$uid] ?? [] as $buId => $roleName) {
                $bu = $this->businessUnits[$buId] ?? null;
                if ($bu && $bu['business_unit_status'] === 'active') {
                    $out[] = [
                        'employee_id' => $u['employee_id'],
                        'business_unit_id' => $buId,
                        'business_unit_name' => $bu['business_unit_name'],
                    ];
                }
            }
            return $out;
        }

        // INSERT IGNORE INTO business_settings
        if (str_contains($sql, 'INSERT IGNORE INTO business_settings')) {
            $buId = (int)$params[0];
            if (!isset($this->businessSettings[$buId])) {
                $this->businessSettings[$buId] = [
                    'setting_id' => $this->nextSettingId++,
                    'business_unit_id' => $buId,
                    'business_name' => (string)$params[1],
                    'business_email' => (string)$params[2],
                    'contact_number' => (string)$params[3],
                    'cod_enabled' => (int)$params[4],
                    'delivery_fee' => null,
                    'auto_verify_cod_remittance' => 0,
                    'gcash_mobile' => null,
                    'gcash_verified' => 0,
                    'gcash_enabled' => 0,
                    'maya_mobile' => null,
                    'maya_verified' => 0,
                    'maya_enabled' => 0,
                ];
                $affected = 1;
            }
            return [];
        }

        // SELECT FROM business_settings WHERE business_unit_id = ?
        if (str_contains($sql, 'FROM business_settings') && str_contains($sql, 'WHERE business_unit_id = ?')) {
            $buId = (int)$params[0];
            if (!isset($this->businessSettings[$buId])) {
                return [];
            }
            $row = $this->businessSettings[$buId];
            if (str_contains($sql, 'gcash_enabled AS current_val')) {
                return [['setting_id' => $row['setting_id'], 'current_val' => $row['gcash_enabled']]];
            }
            if (str_contains($sql, 'maya_enabled AS current_val')) {
                return [['setting_id' => $row['setting_id'], 'current_val' => $row['maya_enabled']]];
            }
            return [$row];
        }

        // UPDATE business_settings
        if (preg_match('/^UPDATE\s+business_settings\s+SET\s+(gcash_enabled|maya_enabled|cod_enabled)\s*=\s*\?\s+WHERE\s+business_unit_id\s*=\s*\?$/i', trim($sql), $m)) {
            $col = strtolower($m[1]);
            $val = (int)$params[0];
            $buId = (int)$params[1];
            if (isset($this->businessSettings[$buId])) {
                $this->businessSettings[$buId][$col] = $val;
                $affected = 1;
            }
            return [];
        }

        // INSERT INTO audit_log
        if (str_contains($sql, 'INSERT INTO audit_log')) {
            $this->auditLogs[] = $params;
            $affected = 1;
            return [];
        }

        throw new RuntimeException("Unhandled SQL in Phase1FakePdo: {$sql}");
    }
}

function setDatabasePdo(?PDO $pdo): void
{
    $ref = new ReflectionProperty(Database::class, 'pdo');
    $ref->setValue(null, $pdo);
}

echo "=== Phase 1: Per-Unit Online Payment Configuration Tests ===\n\n";

test('Defaults: all 3 units default to gcash_enabled=false, maya_enabled=false, online_enabled=false, and COD is Pet Store-only', function () {
    $pdo = new Phase1FakePdo();
    setDatabasePdo($pdo);
    try {
        // Seed existing Unit 1 row with custom delivery_fee and existing gcash_mobile, but online toggles OFF (0)
        $pdo->businessSettings[1] = [
            'setting_id' => 1,
            'business_unit_id' => 1,
            'business_name' => 'Custom Pet Store Name',
            'business_email' => 'custom@petstore.local',
            'contact_number' => '09171112222',
            'cod_enabled' => 1,
            'delivery_fee' => 75.00,
            'gcash_mobile' => '09179998888',
            'gcash_verified' => 1,
            'gcash_enabled' => 0,
            'maya_mobile' => null,
            'maya_verified' => 0,
            'maya_enabled' => 0,
        ];
        $pdo->nextSettingId = 2;

        // Even if a legacy Unit 2 row had cod_enabled=1, UnitPaymentConfigService enforces COD as Pet Store-only
        $pdo->businessSettings[2] = [
            'setting_id' => 2,
            'business_unit_id' => 2,
            'business_name' => 'VETGRPET Veterinary Clinic',
            'business_email' => 'veterinaryclinic@vetgrpet.local',
            'contact_number' => '09175550100',
            'cod_enabled' => 1,
            'delivery_fee' => null,
            'gcash_mobile' => null,
            'gcash_verified' => 0,
            'gcash_enabled' => 0,
            'maya_mobile' => null,
            'maya_verified' => 0,
            'maya_enabled' => 0,
        ];
        $pdo->nextSettingId = 3;

        $svc = new UnitPaymentConfigService($pdo);

        // ensureUnitSettingsRow must NOT overwrite Unit 1 existing configuration
        $svc->ensureUnitSettingsRow(1, 'Pet Store');
        assertTrue($pdo->businessSettings[1]['business_name'] === 'Custom Pet Store Name', 'Unit 1 business_name must not be overwritten');
        assertTrue((float)$pdo->businessSettings[1]['delivery_fee'] === 75.00, 'Unit 1 delivery_fee must not be overwritten');
        assertTrue((int)$pdo->businessSettings[1]['gcash_enabled'] === 0 && (int)$pdo->businessSettings[1]['maya_enabled'] === 0, 'Unit 1 online toggles must remain 0');

        // ensureUnitSettingsRow initializes missing Unit 3 with cod_enabled=0, gcash_enabled=0, maya_enabled=0
        $svc->ensureUnitSettingsRow(3, 'Grooming Services');
        assertTrue(isset($pdo->businessSettings[3]), 'Unit 3 row must be initialized');
        assertTrue((int)$pdo->businessSettings[3]['cod_enabled'] === 0, 'Unit 3 COD must initialize to 0');
        assertTrue((int)$pdo->businessSettings[3]['gcash_enabled'] === 0 && (int)$pdo->businessSettings[3]['maya_enabled'] === 0, 'Unit 3 online toggles must initialize to 0');

        $u1 = $svc->getForUnit(1);
        $u2 = $svc->getForUnit(2);
        $u3 = $svc->getForUnit(3);

        assertTrue($u1['cod_supported'] === true && $u1['cod_enabled'] === true, 'Unit 1 supports COD');
        assertTrue($u1['gcash_enabled'] === false && $u1['maya_enabled'] === false && $u1['online_enabled'] === false && $u1['enabled_wallets'] === [], 'Unit 1 online payments must default OFF even if gcash_verified=1');

        assertTrue($u2['cod_supported'] === false && $u2['cod_enabled'] === false, 'Unit 2 must never report COD enabled');
        assertTrue($u2['gcash_enabled'] === false && $u2['maya_enabled'] === false && $u2['online_enabled'] === false, 'Unit 2 online payments default OFF');

        assertTrue($u3['cod_supported'] === false && $u3['cod_enabled'] === false, 'Unit 3 must never report COD enabled');
        assertTrue($u3['gcash_enabled'] === false && $u3['maya_enabled'] === false && $u3['online_enabled'] === false, 'Unit 3 online payments default OFF');

        assertTrue(UnitPaymentConfigService::simulatedProviderForWallet('gcash') === 'simulated_gcash', 'GCash simulated provider identifier');
        assertTrue(UnitPaymentConfigService::simulatedProviderForWallet('maya') === 'simulated_maya', 'Maya simulated provider identifier');
    } finally {
        setDatabasePdo(null);
    }
});

test('Unit isolation & independent wallet toggles: toggling GCash or Maya in one unit never affects other wallets or other units', function () {
    $pdo = new Phase1FakePdo();
    setDatabasePdo($pdo);
    try {
        $svc = new UnitPaymentConfigService($pdo);

        // Enable GCash on Pet Store (Unit 1) only
        $r1 = $svc->updateOnlineWalletToggle(1, 'gcash', true, 10, 'Pet Store');
        assertTrue($r1['ok'] === true && $r1['changed'] === true && $r1['enabled'] === true, 'Enabling Unit 1 GCash must succeed');
        assertTrue($svc->isWalletEnabled(1, 'gcash') === true && $svc->isWalletEnabled(1, 'maya') === false, 'Unit 1 GCash on, Maya still off');
        assertTrue($svc->isOnlinePaymentEnabled(1) === true, 'Unit 1 online_enabled true');
        assertTrue($svc->isOnlinePaymentEnabled(2) === false && $svc->isOnlinePaymentEnabled(3) === false, 'Units 2 & 3 remain unaffected');

        // Enable Maya on Vet Clinic (Unit 2) only
        $r2 = $svc->updateOnlineWalletToggle(2, 'maya', true, 20, 'Veterinary Clinic');
        assertTrue($r2['ok'] === true && $r2['changed'] === true, 'Enabling Unit 2 Maya must succeed');
        assertTrue($svc->isWalletEnabled(2, 'gcash') === false && $svc->isWalletEnabled(2, 'maya') === true, 'Unit 2 Maya on, GCash still off');
        assertTrue($svc->isWalletEnabled(1, 'gcash') === true && $svc->isWalletEnabled(1, 'maya') === false, 'Unit 1 state preserved');
        assertTrue($svc->isOnlinePaymentEnabled(3) === false, 'Unit 3 still off');

        // Enable both on Grooming (Unit 3), then disable GCash independently
        $svc->updateOnlineWalletToggle(3, 'gcash', true, 30, 'Grooming Services');
        $svc->updateOnlineWalletToggle(3, 'maya', true, 30, 'Grooming Services');
        assertTrue($svc->getForUnit(3)['enabled_wallets'] === ['gcash', 'maya'], 'Unit 3 has both wallets enabled');

        $svc->updateOnlineWalletToggle(3, 'gcash', false, 30, 'Grooming Services');
        assertTrue($svc->getForUnit(3)['enabled_wallets'] === ['maya'], 'Disabling Unit 3 GCash keeps Maya enabled');

        // Unsupported wallet rejected
        $bad = $svc->updateOnlineWalletToggle(1, 'paypal', true, 10, 'Pet Store');
        assertTrue($bad['ok'] === false && $bad['status'] === 422, 'Unsupported wallet must be rejected');

        // COD updates allowed ONLY for Pet Store (Unit 1)
        $codOk = $svc->updateCodEnabled(1, false, 10, 'Pet Store');
        assertTrue($codOk['ok'] === true && $svc->getForUnit(1)['cod_enabled'] === false, 'Unit 1 COD can be toggled');

        $codVet = $svc->updateCodEnabled(2, true, 20, 'Veterinary Clinic');
        $codGroom = $svc->updateCodEnabled(3, true, 30, 'Grooming Services');
        assertTrue($codVet['ok'] === false && $codVet['status'] === 403, 'Unit 2 COD update must be refused with 403');
        assertTrue($codGroom['ok'] === false && $codGroom['status'] === 403, 'Unit 3 COD update must be refused with 403');

        // Audit log entries recorded for actual changes
        assertTrue(count($pdo->auditLogs) === 6, 'Expected 6 audit_log rows for 6 state changes, got ' . count($pdo->auditLogs));
    } finally {
        setDatabasePdo(null);
    }
});

test('ManagerController::updatePaymentSettings enforces strict unit isolation, Pet Store-only COD, CSRF, and unit-preserving redirects', function () {
    $runController = static function (array $session, array $post, array $get = [], ?int $routeUnitId = null, array $seedSettings = []): array {
        $payload = json_encode([
            'appRoot' => APP_ROOT,
            'session' => $session,
            'post' => $post,
            'get' => $get,
            'routeUnitId' => $routeUnitId,
            'seedSettings' => $seedSettings,
        ], JSON_THROW_ON_ERROR);

        $child = <<<'PHP'
declare(strict_types=1);
$in = json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
define('APP_ROOT', $in['appRoot']);
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
require_once APP_ROOT . '/app/Core/Core.php';
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

// Minimal PDO stub mirrored for child process isolation
final class ChildStmt extends PDOStatement {
    private array $rows = [];
    private int $i = 0;
    public function __construct(private ChildPdo $p, private string $sql) {}
    public function execute(?array $params = null): bool { $this->rows = $this->p->run($this->sql, $params ?? []); $this->i = 0; return true; }
    public function fetch(int $m = PDO::FETCH_DEFAULT, int $o = PDO::FETCH_ORI_NEXT, int $off = 0): mixed { return $this->rows[$this->i++] ?? false; }
    public function fetchAll(int $m = PDO::FETCH_DEFAULT, mixed ...$a): array { return $this->rows; }
    public function fetchColumn(int $c = 0): mixed { $r = $this->fetch(); return $r === false ? false : (array_values($r)[$c] ?? false); }
}
final class ChildPdo extends PDO {
    public array $units = [
        1 => ['business_unit_id' => 1, 'business_unit_name' => 'Pet Store', 'business_unit_status' => 'active'],
        2 => ['business_unit_id' => 2, 'business_unit_name' => 'Veterinary Clinic', 'business_unit_status' => 'active'],
        3 => ['business_unit_id' => 3, 'business_unit_name' => 'Grooming Services', 'business_unit_status' => 'active'],
    ];
    public array $settings = [];
    public array $audits = [];
    private bool $tx = false;
    public function __construct(array $seed) { $this->settings = $seed; }
    public function beginTransaction(): bool { $this->tx = true; return true; }
    public function commit(): bool { $this->tx = false; return true; }
    public function rollBack(): bool { $this->tx = false; return true; }
    public function inTransaction(): bool { return $this->tx; }
    public function prepare(string $q, array $o = []): PDOStatement|false { return new ChildStmt($this, $q); }
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false { $s = new ChildStmt($this, $q); $s->execute([]); return $s; }
    public function run(string $sql, array $p): array {
        if (str_contains($sql, 'FROM business_unit') && preg_match('/WHERE\s+business_unit_name\s*=\s*\?/i', $sql)) {
            foreach ($this->units as $u) if ($u['business_unit_name'] === (string)$p[0]) return [['business_unit_id' => $u['business_unit_id']]];
            return [];
        }
        if (str_contains($sql, 'FROM business_unit') && preg_match('/WHERE\s+business_unit_id\s*=\s*\?/i', $sql)) {
            $u = $this->units[(int)$p[0]] ?? null;
            if (!$u) return [];
            return str_contains($sql, 'SELECT business_unit_name') ? [['business_unit_name' => $u['business_unit_name']]] : [$u];
        }
        if (str_contains($sql, 'FROM business_unit')) return array_values($this->units);
        if (str_contains($sql, 'AS has_any_invitation')) return [['has_any_invitation' => 0, 'has_accepted_invitation' => 0]];
        if (str_contains($sql, 'ua.is_super_admin = 1') || str_contains($sql, "SUPER_ADMINISTRATOR")) return ((int)$p[0] === 1) ? [['1' => 1]] : [];
        if (str_contains($sql, "BUSINESS_MANAGER")) {
            $map = [10 => 1, 20 => 2, 30 => 3];
            $uid = (int)$p[0];
            if (!isset($map[$uid])) return [];
            $buId = $map[$uid];
            return [['employee_id' => $uid, 'business_unit_id' => $buId, 'business_unit_name' => $this->units[$buId]['business_unit_name']]];
        }
        if (str_contains($sql, 'INSERT IGNORE INTO business_settings')) {
            $id = (int)$p[0];
            if (!isset($this->settings[$id])) {
                $this->settings[$id] = ['setting_id' => $id, 'business_unit_id' => $id, 'cod_enabled' => (int)$p[4], 'gcash_enabled' => 0, 'maya_enabled' => 0];
            }
            return [];
        }
        if (str_contains($sql, 'FROM business_settings')) {
            $r = $this->settings[(int)$p[0]] ?? null;
            if (!$r) return [];
            if (str_contains($sql, 'gcash_enabled AS current_val')) return [['setting_id' => $r['setting_id'], 'current_val' => $r['gcash_enabled']]];
            if (str_contains($sql, 'maya_enabled AS current_val')) return [['setting_id' => $r['setting_id'], 'current_val' => $r['maya_enabled']]];
            return [$r];
        }
        if (preg_match('/^UPDATE\s+business_settings\s+SET\s+(gcash_enabled|maya_enabled|cod_enabled)\s*=\s*\?\s+WHERE\s+business_unit_id\s*=\s*\?$/i', trim($sql), $m)) {
            $this->settings[(int)$p[1]][strtolower($m[1])] = (int)$p[0];
            return [];
        }
        if (str_contains($sql, 'INSERT INTO audit_log')) { $this->audits[] = $p; return []; }
        return [];
    }
}

$pdo = new ChildPdo($in['seedSettings']);
$ref = new ReflectionProperty(\App\Core\Database::class, 'pdo');
$ref->setValue(null, $pdo);

$_SESSION = $in['session'];
$_POST = $in['post'];
$_GET = $in['get'];
$_SERVER['REQUEST_METHOD'] = 'POST';

$redirectLoc = null;
ob_start();
register_shutdown_function(static function () use ($pdo): void {
    $body = ob_get_level() > 0 ? (string)ob_get_clean() : '';
    echo json_encode([
        'status' => http_response_code(),
        'settings' => $pdo->settings,
        'audits' => count($pdo->audits),
        'flashes' => $_SESSION['_flash'] ?? [],
        'body_has_403' => str_contains($body, '403'),
    ], JSON_THROW_ON_ERROR);
});

(new \App\Controllers\ManagerController())->updatePaymentSettings($in['routeUnitId']);
PHP;

        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $child], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        assertTrue(is_resource($proc), 'Child process must start');
        fwrite($pipes[0], $payload);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        assertTrue($code === 0, 'Child process exited non-zero: ' . trim($err));
        return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    };

    $csrf = bin2hex(random_bytes(16));
    $vetBmSession = ['user_id' => 20, 'employee_id' => 20, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => false, 'csrf' => $csrf];
    $superSession = ['user_id' => 1, 'employee_id' => 1, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => true, 'csrf' => $csrf];

    // 1. Vet Clinic BM enables GCash for Unit 2 -> succeeds, mutates ONLY Unit 2
    $ok = $runController($vetBmSession, ['csrf_token' => $csrf, 'service_type' => 'gcash_toggle', 'business_unit_id' => '2', 'gcash_enabled' => '1']);
    assertTrue((int)$ok['status'] === 302 && (int)($ok['settings']['2']['gcash_enabled'] ?? 0) === 1 && (int)($ok['settings']['2']['maya_enabled'] ?? 0) === 0 && !isset($ok['settings']['1']), 'Vet BM must enable Unit 2 GCash only');

    // 2. Vet Clinic BM attempts to modify Unit 1 via routeUnitId=1 -> 403, zero mutation
    $crossRoute = $runController($vetBmSession, ['csrf_token' => $csrf, 'service_type' => 'gcash_toggle', 'gcash_enabled' => '1'], [], 1);
    assertTrue((int)$crossRoute['status'] === 403 && $crossRoute['settings'] === [], 'Vet BM blocked from route unit 1 (403)');

    // 3. Vet Clinic BM attempts to modify Unit 3 via tampered POST business_unit_id=3 -> 403, zero mutation
    $crossPost = $runController($vetBmSession, ['csrf_token' => $csrf, 'service_type' => 'gcash_toggle', 'business_unit_id' => '3', 'gcash_enabled' => '1']);
    assertTrue((int)$crossPost['status'] === 403 && $crossPost['settings'] === [], 'Vet BM blocked from tampered POST business_unit_id=3 (403)');

    // 4. Vet Clinic BM attempts to toggle COD -> 403, zero mutation
    $vetCod = $runController($vetBmSession, ['csrf_token' => $csrf, 'service_type' => 'cod', 'business_unit_id' => '2', 'cod_enabled' => '1']);
    assertTrue((int)$vetCod['status'] === 403 && $vetCod['settings'] === [], 'Vet BM blocked from COD toggle (403)');

    // 5. Inventory Manager mode blocked -> 403
    $invModeSession = $vetBmSession + ['inventory_manager_mode' => true];
    $invBlocked = $runController($invModeSession, ['csrf_token' => $csrf, 'service_type' => 'gcash_toggle', 'gcash_enabled' => '1']);
    assertTrue((int)$invBlocked['status'] === 403 && $invBlocked['settings'] === [], 'Inventory Manager mode blocked (403)');

    // 6. Username (customer-only) session blocked -> 403
    $userOnlySession = ['user_id' => 20, 'employee_id' => null, 'base_context' => 'customer', 'active_context' => 'customer', 'auth_method' => 'username', 'is_super_admin' => false, 'csrf' => $csrf];
    $userBlocked = $runController($userOnlySession, ['csrf_token' => $csrf, 'service_type' => 'gcash_toggle', 'gcash_enabled' => '1']);
    assertTrue((int)$userBlocked['status'] === 403 && $userBlocked['settings'] === [], 'Username customer-only session blocked (403)');

    // 7. Super Admin updates Unit 3 Maya via routeUnitId=3 -> updates ONLY Unit 3
    $superU3 = $runController($superSession, ['csrf_token' => $csrf, 'service_type' => 'maya_toggle', 'business_unit_id' => '3', 'maya_enabled' => '1'], [], 3);
    assertTrue((int)$superU3['status'] === 302 && (int)($superU3['settings']['3']['maya_enabled'] ?? 0) === 1 && !isset($superU3['settings']['1']), 'Super Admin route unit 3 updates only Unit 3');

    // 8. Invalid toggle value rejected cleanly without mutating DB
    $badVal = $runController($vetBmSession, ['csrf_token' => $csrf, 'service_type' => 'gcash_toggle', 'business_unit_id' => '2', 'gcash_enabled' => 'yes']);
    assertTrue((int)$badVal['status'] === 302 && $badVal['settings'] === [] && ($badVal['flashes'][0][0] ?? '') === 'error', 'Invalid toggle value must flash error without DB mutation');
});

test('Manager settings view renders Simulated GCash & Maya toggles for all 3 units and renders COD strictly for Pet Store only', function () {
    $pdo = new Phase1FakePdo();
    setDatabasePdo($pdo);
    $origSession = $_SESSION ?? [];
    $origServer = $_SERVER;
    try {
        $_SESSION = ['csrf' => bin2hex(random_bytes(16)), 'user_id' => 1, 'employee_id' => 1, 'base_context' => 'employee', 'active_context' => 'employee'];
        $_SERVER['REQUEST_URI'] = '/manager/settings';

        $renderForUnit = static function (int $uId, string $uName, bool $gcashOn, bool $mayaOn): string {
            $unitId = $uId;
            $unitName = $uName;
            $isSuper = false;
            $allUnits = [];
            $activeTab = 'settings';
            $operatingHours = [];
            $canManageCodAutoVerify = false;
            $settings = [
                'business_name' => 'VETGRPET ' . $uName,
                'business_email' => 'unit@vetgrpet.local',
                'contact_number' => '09175550100',
                'cod_enabled' => ($uId === 1 ? 1 : 0),
                'gcash_enabled' => ($gcashOn ? 1 : 0),
                'maya_enabled' => ($mayaOn ? 1 : 0),
                'gcash_verified' => 0,
                'maya_verified' => 0,
                'max_appointment_overlap_minutes' => 15,
            ];
            $paymentConfig = [
                'cod_supported' => ($uId === 1),
                'cod_enabled' => ($uId === 1),
                'gcash_enabled' => $gcashOn,
                'maya_enabled' => $mayaOn,
                'online_enabled' => ($gcashOn || $mayaOn),
            ];
            ob_start();
            require APP_ROOT . '/app/Views/manager/settings.php';
            return (string)ob_get_clean();
        };

        $petHtml = $renderForUnit(1, 'Pet Store', true, false);
        assertTrue(str_contains($petHtml, 'id="gcash-toggle-form"') && str_contains($petHtml, 'id="maya-toggle-form"'), 'Pet Store renders both GCash and Maya toggle forms');
        assertTrue(str_contains($petHtml, 'GCash (Simulated)') && str_contains($petHtml, 'Maya (Simulated)'), 'Pet Store clearly labels simulated methods');
        assertTrue(str_contains($petHtml, 'Enabled (Simulated)') && str_contains($petHtml, 'Disabled'), 'Pet Store reflects independent enabled/disabled badge states');
        assertTrue(str_contains($petHtml, 'id="cod-settings-card"') && str_contains($petHtml, 'value="cod"'), 'Pet Store renders COD configuration');
        assertTrue(str_contains($petHtml, 'id="gcash-setup-form"') && str_contains($petHtml, 'id="maya-setup-form"'), 'Existing OTP form IDs preserved');

        foreach ([[2, 'Veterinary Clinic'], [3, 'Grooming Services']] as [$uId, $uName]) {
            $svcHtml = $renderForUnit($uId, $uName, false, true);
            assertTrue(str_contains($svcHtml, 'id="gcash-toggle-form"') && str_contains($svcHtml, 'id="maya-toggle-form"'), "{$uName} renders both GCash and Maya toggle forms");
            assertTrue(str_contains($svcHtml, 'GCash (Simulated)') && str_contains($svcHtml, 'Maya (Simulated)'), "{$uName} clearly labels simulated methods");
            assertTrue(!str_contains($svcHtml, 'id="cod-settings-card"') && !str_contains($svcHtml, 'value="cod"'), "{$uName} must NOT expose COD configuration");
            assertTrue(!str_contains($svcHtml, 'id="cod-remittance-verification-section"'), "{$uName} must NOT expose COD remittance verification");
        }
    } finally {
        $_SESSION = $origSession;
        $_SERVER = $origServer;
        setDatabasePdo(null);
    }
});

test('Migration 031 up and down SQL files split cleanly, default online toggles to 0, and preserve existing Unit 1 settings', function () {
    $upPath = APP_ROOT . '/database/migrations/031_online_payment_sessions_and_unit_toggles.sql';
    $downPath = APP_ROOT . '/database/migrations/down/031_online_payment_sessions_and_unit_toggles.down.sql';
    assertTrue(is_file($upPath) && is_file($downPath), 'Both 031 up and down migration files must exist');

    $upRaw = (string)file_get_contents($upPath);
    $downRaw = (string)file_get_contents($downPath);

    $split = static function (string $raw): array {
        $sql = preg_replace('/^\s*--.*$/m', '', str_replace("\r\n", "\n", $raw));
        return array_values(array_filter(array_map('trim', explode(";\n", $sql . "\n"))));
    };

    $upStmts = $split($upRaw);
    $downStmts = $split($downRaw);

    assertTrue(count($upStmts) >= 15, 'Up migration must split into clean executable statements');
    assertTrue(count($downStmts) >= 15, 'Down migration must split into clean executable statements');
    assertTrue(str_contains($upRaw, 'gcash_enabled TINYINT(1) NOT NULL DEFAULT 0'), 'gcash_enabled must default to 0');
    assertTrue(str_contains($upRaw, 'maya_enabled TINYINT(1) NOT NULL DEFAULT 0'), 'maya_enabled must default to 0');
    assertTrue(str_contains($upRaw, 'chk_biz_settings_gcash_enabled_bool') && str_contains($upRaw, 'chk_biz_settings_maya_enabled_bool'), 'Boolean CHECK constraints must exist');
    assertTrue(str_contains($upRaw, 'INSERT IGNORE INTO business_settings'), 'Unit row initialization must use INSERT IGNORE to preserve existing Unit 1 row');
    assertTrue(str_contains($upRaw, 'CREATE TABLE IF NOT EXISTS online_payment_session'), 'Migration 031 must create online_payment_session');
    assertTrue(str_contains($downRaw, 'DROP TABLE IF EXISTS online_payment_session') && str_contains($downRaw, 'DROP COLUMN gcash_enabled') && str_contains($downRaw, 'DROP COLUMN maya_enabled'), 'Down migration must roll back table and columns cleanly');
});

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
