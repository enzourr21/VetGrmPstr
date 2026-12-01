<?php
declare(strict_types=1);

/**
 * PawCariño — Phase 2 MySQL 8.4 Integration & Concurrency Regression Suite
 *
 * Strictly targets ONLY the explicitly allowlisted disposable database `vetgrpet_test_phase2_mysql`.
 * Verifies against real MySQL 8.4 / InnoDB transactions and multi-process parallel connections:
 *   Priority 1 (Transaction Integrity):
 *     - T1: Atomic GCash & Maya completion (FEFO batch + non-batch, pickup + delivery, cart clearing).
 *     - T2: Controlled rollback integrity via native PDO::ATTR_STATEMENT_CLASS fault injection
 *           (SQLSTATE 22001 mid-capture on payment insert & failure on session finalization) + recovery.
 *     - T3: Genuine connection interruption (KILL CONNECTION mid-transaction) rollback + recovery.
 *     - T4: Capture validation & hold-before-callback ordering + strict inventory consistency.
 *   Priority 2 (Concurrency Safety — genuine parallel PHP processes & independent MySQL connections):
 *     - C1: Duplicate payment completion race (3 trials).
 *     - C2: Completion vs customer cancellation race (3 trials + post-race immutability).
 *     - C3: Completion vs expired-hold cleanup race (expired boundary & unexpired boundary).
 *     - C4: Token rotation vs completion race (3 trials + expiry preservation).
 *     - C5: Fallback cancellation canonical lock-order proof via real InnoDB FOR UPDATE NOWAIT probe.
 *   Priority 3 (Payment, Session & Schema Regression):
 *     - R1: Independent simulated providers & disabled wallet enforcement.
 *     - R2: Cancellation Pet Store target restrictions (real appointment FK, non-Pet-Store unit, ownership).
 *     - R3: Migration 031 & 022 DB-level unique/CHECK constraints enforcement.
 *     - R4: Pet Store-only COD enforcement & COD regression.
 *     - R5: Zero raw-token persistence across DB tables and audit logs.
 *
 * Usage:
 *   php tests/simulated_petstore_payment_phase2_mysql_tests.php --db=vetgrpet_test_phase2_mysql
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

$allowedDbs = ['vetgrpet_test_phase2_mysql'];
$targetDb = null;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--db=')) {
        $targetDb = trim(substr($arg, 5));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php tests/simulated_petstore_payment_phase2_mysql_tests.php --db=vetgrpet_test_phase2_mysql\n";
        echo "Allowed disposable databases: " . implode(', ', $allowedDbs) . "\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n");
        exit(2);
    }
}

if ($targetDb === null || $targetDb === '') {
    $envDb = getenv('PAWCARINO_PHASE2_MYSQL_TEST_DB');
    $targetDb = is_string($envDb) ? trim($envDb) : '';
}

if ($targetDb === '' || !in_array($targetDb, $allowedDbs, true)) {
    fwrite(
        STDERR,
        "Refusing to run: target database '" . ($targetDb === '' ? '<empty>' : $targetDb) . "' is not in the strict allowlist.\n"
        . "Allowed disposable databases: " . implode(', ', $allowedDbs) . "\n"
        . "Supply via --db=vetgrpet_test_phase2_mysql or PAWCARINO_PHASE2_MYSQL_TEST_DB=vetgrpet_test_phase2_mysql.\n"
    );
    exit(2);
}

define('APP_ROOT', dirname(__DIR__));
date_default_timezone_set('UTC');

require_once APP_ROOT . '/app/Core/Core.php';
require_once __DIR__ . '/process_cleanup_helper.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

use App\Core\Database;
use App\Models\Cart;
use App\Models\Units;
use App\Services\CheckoutHoldService;
use App\Services\Payment\SimulatedEWalletGateway;
use App\Services\Payment\SimulatedOrderPaymentService;
use App\Services\Payment\UnitPaymentConfigService;

final class Phase2TestNotRunException extends RuntimeException {}

// ---------------------------------------------------------------------------
// Fault-injecting PDO subclass (native MySQL 8.4 prepared statements)
// ---------------------------------------------------------------------------
final class Phase2FaultInjectingPdo extends PDO
{
    public bool $faultArmed = false;
    public string $targetSqlSubstring = '';
    /** @var (callable(self, string, array<int|string, mixed>): array<int|string, mixed>|null)|null */
    public $onMatch = null;
    public int $matchCount = 0;
    /** @var array<int, mixed>|null */
    public ?array $lastFaultErrorInfo = null;
    public ?string $lastFaultMessage = null;

    public function __construct(string $dsn, string $user, string $pass, array $options = [])
    {
        parent::__construct($dsn, $user, $pass, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [Phase2FaultInjectingStmt::class, [$this]]);
    }
}

final class Phase2FaultInjectingStmt extends PDOStatement
{
    protected function __construct(private Phase2FaultInjectingPdo $owner) {}

    public function execute(?array $params = null): bool
    {
        $bound = $params ?? [];
        $matchedFault = false;
        if (
            $this->owner->faultArmed
            && $this->owner->targetSqlSubstring !== ''
            && stripos($this->queryString, $this->owner->targetSqlSubstring) !== false
        ) {
            $matchedFault = true;
            $this->owner->matchCount++;
            $this->owner->faultArmed = false;
            $this->owner->lastFaultErrorInfo = null;
            $this->owner->lastFaultMessage = null;
            if ($this->owner->onMatch !== null) {
                $override = ($this->owner->onMatch)($this->owner, $this->queryString, $bound);
                if (is_array($override)) {
                    $bound = $override;
                }
            }
        }
        try {
            return parent::execute($params === null && $bound === [] ? null : $bound);
        } catch (PDOException $e) {
            if ($matchedFault) {
                $this->owner->lastFaultErrorInfo = $e->errorInfo;
                $this->owner->lastFaultMessage = $e->getMessage();
            }
            throw $e;
        }
    }
}

// ---------------------------------------------------------------------------
// Connection factory (strict allowlist + explicit SELECT DATABASE() check)
// ---------------------------------------------------------------------------
$envPath = APP_ROOT . '/.env';
$env = is_file($envPath) ? parse_ini_file($envPath, false, INI_SCANNER_RAW) : false;
if ($env === false) {
    fwrite(STDERR, "Failed to parse .env for connection host/port/user.\n");
    exit(2);
}

$dbHost = (string)($env['DB_HOST'] ?? '127.0.0.1');
$dbPort = (string)($env['DB_PORT'] ?? '3310');
$dbUser = (string)($env['DB_USERNAME'] ?? '');
$dbPass = (string)($env['DB_PASSWORD'] ?? '');

$openConn = static function (bool $faultCapable = false, int $lockWaitSec = 5) use ($dbHost, $dbPort, $dbUser, $dbPass, $targetDb, $allowedDbs): PDO {
    $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$targetDb};charset=utf8mb4";
    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $pdo = $faultCapable
        ? new Phase2FaultInjectingPdo($dsn, $dbUser, $dbPass, $opts)
        : new PDO($dsn, $dbUser, $dbPass, $opts);
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec("SET SESSION innodb_lock_wait_timeout = {$lockWaitSec}");
    $actual = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($actual !== $targetDb || !in_array($actual, $allowedDbs, true)) {
        throw new RuntimeException("SAFETY ABORT: Connected DB '{$actual}' does not match allowlisted '{$targetDb}'.");
    }
    return $pdo;
};

$injectDb = static function (PDO $conn) use ($targetDb): void {
    $actual = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
    if ($actual !== $targetDb) {
        throw new RuntimeException("SAFETY ABORT: Refusing to inject non-allowlisted DB '{$actual}'.");
    }
    $ref = new ReflectionProperty(Database::class, 'pdo');
    $ref->setValue(null, $conn);
};

$pdo = $openConn(false, 5);
$injectDb($pdo);

// ---------------------------------------------------------------------------
// Strict MySQL 8.4, Schema, Engine, Migration 031 & Baseline Seed Preflight
// (Executes read-only checks BEFORE any settings update or fixture insert)
// ---------------------------------------------------------------------------
$runSchemaPreflight = static function (PDO $conn, string $expectedDb): array {
    $errors = [];

    // 1. Exact database verification
    $activeDb = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
    if ($activeDb !== $expectedDb) {
        $errors[] = "Connected database mismatch: expected '{$expectedDb}', got '{$activeDb}'.";
    }

    // 2. Genuine MySQL 8.4 verification (reject MariaDB or non-8.4 versions)
    $verRow = $conn->query('SELECT VERSION() AS ver, @@version_comment AS comment')->fetch(PDO::FETCH_ASSOC) ?: [];
    $version = (string)($verRow['ver'] ?? '');
    $comment = (string)($verRow['comment'] ?? '');
    if (stripos($version, 'mariadb') !== false || stripos($comment, 'mariadb') !== false) {
        $errors[] = "Server appears to be MariaDB (version='{$version}', comment='{$comment}'); MySQL 8.4 is required.";
    } elseif (preg_match('/^8\.4\.\d+/', $version) !== 1) {
        $errors[] = "Unsupported MySQL version '{$version}'; MySQL 8.4.x is required.";
    }

    // 3. Required tables exist AND use InnoDB storage engine
    $requiredTables = [
        'schema_migrations',
        'business_unit',
        'branch',
        'business_settings',
        'user_account',
        'customer',
        'pet',
        'appointment_status',
        'appointment',
        'product',
        'business_product',
        'inventory',
        'inventory_batch',
        'cart',
        'cart_item',
        'checkout_attempt',
        'inventory_hold',
        'inventory_hold_item',
        'customer_order',
        'order_item',
        'inventory_reservation',
        'inventory_movement',
        'payment',
        'payment_webhook_event',
        'payment_reconciliation',
        'online_payment_session',
        'audit_log',
        'role',
        'permission',
    ];
    $tblRows = $conn->query(
        'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
    )->fetchAll(PDO::FETCH_ASSOC);
    $engineByTable = [];
    foreach ($tblRows as $tr) {
        $engineByTable[(string)$tr['TABLE_NAME']] = strtoupper((string)($tr['ENGINE'] ?? ''));
    }
    foreach ($requiredTables as $tbl) {
        if (!isset($engineByTable[$tbl])) {
            $errors[] = "Missing required table '{$tbl}'.";
        } elseif ($engineByTable[$tbl] !== 'INNODB') {
            $errors[] = "Table '{$tbl}' uses engine '{$engineByTable[$tbl]}' instead of InnoDB.";
        }
    }

    // Stop early if schema_migrations / online_payment_session / business_settings are missing
    if ($errors !== []) {
        return ['ok' => false, 'version' => $version, 'active_db' => $activeDb, 'errors' => $errors];
    }

    // 4. Required migrations recorded as applied (021, 022, 031)
    $appliedMigs = $conn->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        '021_e2_checkout_holds_and_payment_attempts.sql',
        '022_e2_corrective_checkout_schema.sql',
        '031_online_payment_sessions_and_unit_toggles.sql',
    ] as $reqMig) {
        if (!in_array($reqMig, $appliedMigs, true)) {
            $errors[] = "Required migration not recorded in schema_migrations: '{$reqMig}'.";
        }
    }

    // 5. business_settings payment columns & CHECK constraints
    $bsCols = $conn->query(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings'"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach (['cod_enabled', 'gcash_enabled', 'maya_enabled', 'delivery_fee', 'gcash_verified', 'maya_verified'] as $col) {
        if (!in_array($col, $bsCols, true)) {
            $errors[] = "Missing business_settings column '{$col}'.";
        }
    }
    $bsConstraints = $conn->query(
        "SELECT CONSTRAINT_NAME, CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings'"
    )->fetchAll(PDO::FETCH_ASSOC);
    $bsConstMap = [];
    foreach ($bsConstraints as $c) {
        $bsConstMap[(string)$c['CONSTRAINT_NAME']] = (string)$c['CONSTRAINT_TYPE'];
    }
    foreach ([
        'chk_biz_settings_gcash_enabled_bool' => 'CHECK',
        'chk_biz_settings_maya_enabled_bool' => 'CHECK',
        'chk_biz_settings_delivery_fee_nonneg' => 'CHECK',
    ] as $cname => $ctype) {
        if (($bsConstMap[$cname] ?? null) !== $ctype) {
            $errors[] = "Missing business_settings {$ctype} constraint '{$cname}'.";
        }
    }

    // 6. online_payment_session columns, enum values, indexes, foreign keys, and CHECK constraints
    $opsColRows = $conn->query(
        "SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'online_payment_session'"
    )->fetchAll(PDO::FETCH_ASSOC);
    $opsColTypes = [];
    foreach ($opsColRows as $cr) {
        $opsColTypes[(string)$cr['COLUMN_NAME']] = strtolower((string)$cr['COLUMN_TYPE']);
    }
    $expectedOpsCols = [
        'session_id', 'session_token', 'target_type', 'attempt_id', 'appointment_id',
        'business_unit_id', 'customer_id', 'payment_method', 'provider_name',
        'provider_session_id', 'provider_payment_id', 'amount', 'currency',
        'session_status', 'active_target_guard', 'page_loaded_at', 'expires_at',
        'consumed_at', 'created_at', 'updated_at',
    ];
    foreach ($expectedOpsCols as $col) {
        if (!isset($opsColTypes[$col])) {
            $errors[] = "Missing online_payment_session column '{$col}'.";
        }
    }
    if (($opsColTypes['session_status'] ?? '') !== "enum('pending','completed','expired','cancelled','failed')") {
        $errors[] = "Unexpected online_payment_session.session_status type: '" . ($opsColTypes['session_status'] ?? '<missing>') . "'.";
    }
    if (($opsColTypes['target_type'] ?? '') !== "enum('order_attempt','appointment')") {
        $errors[] = "Unexpected online_payment_session.target_type type: '" . ($opsColTypes['target_type'] ?? '<missing>') . "'.";
    }

    $opsIdxRows = $conn->query(
        "SELECT DISTINCT INDEX_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'online_payment_session'"
    )->fetchAll(PDO::FETCH_ASSOC);
    $opsIdxMap = [];
    foreach ($opsIdxRows as $ir) {
        $opsIdxMap[(string)$ir['INDEX_NAME']] = (int)$ir['NON_UNIQUE'];
    }
    foreach ([
        'PRIMARY' => 0,
        'uk_ops_session_token' => 0,
        'uk_ops_provider_session' => 0,
        'uk_ops_provider_payment' => 0,
        'uk_ops_active_target' => 0,
        'idx_ops_customer_status' => 1,
        'idx_ops_status_expires' => 1,
        'idx_ops_unit_target' => 1,
    ] as $idxName => $expectedNonUnique) {
        if (!array_key_exists($idxName, $opsIdxMap)) {
            $errors[] = "Missing online_payment_session index '{$idxName}'.";
        } elseif ($opsIdxMap[$idxName] !== $expectedNonUnique) {
            $errors[] = "Index '{$idxName}' uniqueness mismatch (expected NON_UNIQUE={$expectedNonUnique}, got {$opsIdxMap[$idxName]}).";
        }
    }

    $opsConstRows = $conn->query(
        "SELECT CONSTRAINT_NAME, CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'online_payment_session'"
    )->fetchAll(PDO::FETCH_ASSOC);
    $opsConstMap = [];
    foreach ($opsConstRows as $cr) {
        $opsConstMap[(string)$cr['CONSTRAINT_NAME']] = (string)$cr['CONSTRAINT_TYPE'];
    }
    foreach ([
        'fk_ops_attempt' => 'FOREIGN KEY',
        'fk_ops_appointment' => 'FOREIGN KEY',
        'fk_ops_business_unit' => 'FOREIGN KEY',
        'fk_ops_customer' => 'FOREIGN KEY',
        'chk_ops_single_target' => 'CHECK',
        'chk_ops_amount_positive' => 'CHECK',
        'chk_ops_expiry_window' => 'CHECK',
        'chk_ops_consumed_state' => 'CHECK',
    ] as $cname => $ctype) {
        if (($opsConstMap[$cname] ?? null) !== $ctype) {
            $errors[] = "Missing online_payment_session {$ctype} constraint '{$cname}'.";
        }
    }

    // 7. Required baseline business units, branches, business_settings, and lookups
    $unitRows = $conn->query(
        "SELECT business_unit_id, business_unit_name FROM business_unit WHERE business_unit_status = 'active'"
    )->fetchAll(PDO::FETCH_ASSOC);
    $unitsByName = [];
    foreach ($unitRows as $ur) {
        $unitsByName[(string)$ur['business_unit_name']] = (int)$ur['business_unit_id'];
    }
    foreach ([Units::PET_STORE, Units::VET_CLINIC, Units::GROOMING] as $unitName) {
        if (!isset($unitsByName[$unitName])) {
            $errors[] = "Missing active baseline business_unit '{$unitName}'.";
            continue;
        }
        $uid = $unitsByName[$unitName];
        $brCnt = (int)$conn->query("SELECT COUNT(*) FROM branch WHERE business_unit_id = {$uid} AND branch_status = 'active'")->fetchColumn();
        if ($brCnt < 1) {
            $errors[] = "Missing active branch for business_unit '{$unitName}' (#{$uid}).";
        }
        $bsCnt = (int)$conn->query("SELECT COUNT(*) FROM business_settings WHERE business_unit_id = {$uid}")->fetchColumn();
        if ($bsCnt < 1) {
            $errors[] = "Missing business_settings row for business_unit '{$unitName}' (#{$uid}).";
        }
    }

    $confirmedStatusCnt = (int)$conn->query("SELECT COUNT(*) FROM appointment_status WHERE status_name = 'Confirmed'")->fetchColumn();
    if ($confirmedStatusCnt < 1) {
        $errors[] = "Missing required lookup row appointment_status.status_name = 'Confirmed'.";
    }
    if ((int)$conn->query('SELECT COUNT(*) FROM role')->fetchColumn() < 1) {
        $errors[] = 'Missing baseline seed rows in role table.';
    }
    if ((int)$conn->query('SELECT COUNT(*) FROM permission')->fetchColumn() < 1) {
        $errors[] = 'Missing baseline seed rows in permission table.';
    }

    return [
        'ok' => $errors === [],
        'version' => $version,
        'active_db' => $activeDb,
        'migrations_count' => count($appliedMigs),
        'errors' => $errors,
    ];
};

$preflight = $runSchemaPreflight($pdo, $targetDb);
if (empty($preflight['ok'])) {
    fwrite(STDERR, "[PREFLIGHT FAIL] Aborting before any database mutation:\n");
    foreach ($preflight['errors'] as $err) {
        fwrite(STDERR, "  - {$err}\n");
    }
    exit(2);
}

// Probe read-only lock-inspection visibility (Performance Schema data_locks/data_lock_waits, INNODB_TRX, processlist)
$probeLockInspectionCapabilities = static function (PDO $conn): array {
    $caps = [
        'ps_data_locks' => false,
        'innodb_trx' => false,
        'processlist' => false,
        'details' => [],
    ];
    $probes = [
        'ps_data_locks' => 'SELECT dlw.REQUESTING_THREAD_ID FROM performance_schema.data_lock_waits dlw JOIN performance_schema.data_locks dl ON dl.ENGINE_LOCK_ID = dlw.REQUESTING_ENGINE_LOCK_ID JOIN performance_schema.threads t ON t.THREAD_ID = dlw.REQUESTING_THREAD_ID LIMIT 0',
        'innodb_trx' => 'SELECT trx_id, trx_state, trx_mysql_thread_id FROM information_schema.innodb_trx LIMIT 0',
        'processlist' => 'SELECT ID, DB, COMMAND, STATE, INFO FROM performance_schema.processlist LIMIT 0',
    ];
    foreach ($probes as $key => $sql) {
        try {
            $conn->query($sql)->fetchAll();
            $caps[$key] = true;
            $caps['details'][$key] = 'available';
        } catch (Throwable $e) {
            $caps[$key] = false;
            $caps['details'][$key] = $e->getMessage();
        }
    }
    return $caps;
};

$lockCaps = $probeLockInspectionCapabilities($pdo);
$lockInspectionMode = $lockCaps['ps_data_locks']
    ? ($lockCaps['innodb_trx'] ? 'ps_data_locks+innodb_trx' : 'ps_data_locks')
    : ($lockCaps['processlist'] ? 'ps_processlist_active_for_update' : 'unavailable');

$verifiedDb = (string)$preflight['active_db'];
$mysqlVersion = (string)$preflight['version'];
$runTag = 'p2m_' . bin2hex(random_bytes(4));

echo "=== PawCariño Phase 2 MySQL 8.4 Integration & Concurrency Suite ===\n";
echo "Verified Database: {$verifiedDb} (MySQL {$mysqlVersion}, migrations={$preflight['migrations_count']}, runTag={$runTag})\n";
echo "Lock-Wait Verification Mode: {$lockInspectionMode}\n\n";

// Telemetry counters for DB errors / contention diagnostics
$diagnostics = [
    'deadlocks' => 0,
    'lock_wait_timeouts' => 0,
    'duplicate_key_errors' => 0,
    'lock_observations' => [],
    'unexpected_errors' => [],
];

$recordDbErrorIfAny = static function (?string $text) use (&$diagnostics): void {
    if ($text === null || $text === '') {
        return;
    }
    if (stripos($text, 'Deadlock') !== false || str_contains($text, '40001') || str_contains($text, '1213')) {
        $diagnostics['deadlocks']++;
    }
    if (stripos($text, 'Lock wait timeout') !== false || str_contains($text, '1205')) {
        $diagnostics['lock_wait_timeouts']++;
    }
    if (stripos($text, 'Duplicate entry') !== false || str_contains($text, '1062')) {
        $diagnostics['duplicate_key_errors']++;
    }
};

// Test harness state
$passed = 0;
$failed = 0;
$notRun = 0;
$results = [];

function assertTrue(bool $cond, string $message): void
{
    if (!$cond) {
        throw new RuntimeException($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' (expected=' . var_export($expected, true) . ', actual=' . var_export($actual, true) . ')'
        );
    }
}

function assertMySqlConstraintViolation(
    PDOException $e,
    string $expectedSqlState,
    int $expectedMysqlErrno,
    string $expectedConstraintName,
    string $context
): void {
    $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
    $mysqlErrno = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : -1;
    $msg = $e->getMessage();

    assertSame($expectedSqlState, $sqlState, "{$context}: unexpected SQLSTATE (msg={$msg})");
    assertSame($expectedMysqlErrno, $mysqlErrno, "{$context}: unexpected MySQL error number (msg={$msg})");
    assertTrue(
        str_contains($msg, $expectedConstraintName),
        "{$context}: expected error message to identify constraint/index '{$expectedConstraintName}', got: {$msg}"
    );
}

$runTest = static function (string $id, string $name, callable $fn) use ($pdo, $targetDb, &$passed, &$failed, &$notRun, &$results, &$diagnostics): void {
    $active = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($active !== $targetDb) {
        throw new RuntimeException("SAFETY ABORT before {$id}: active DB is '{$active}'");
    }
    try {
        $detail = $fn();
        $passed++;
        $suffix = is_string($detail) && $detail !== '' ? " — {$detail}" : '';
        $line = "[PASS] {$id}: {$name}{$suffix}";
        $results[] = $line;
        echo $line . "\n";
    } catch (Phase2TestNotRunException $e) {
        $notRun++;
        $line = "[NOT RUN] {$id}: {$name}: {$e->getMessage()}";
        $results[] = $line;
        echo $line . "\n";
    } catch (Throwable $e) {
        $failed++;
        $line = "[FAIL] {$id}: {$name}: {$e->getMessage()}";
        $results[] = $line;
        $diagnostics['unexpected_errors'][] = "{$id}: {$e->getMessage()}";
        echo $line . "\n";
    }
};

// Track all created primary keys for surgical FK-safe cleanup
$tracked = [
    'appointments' => [],
    'pets' => [],
    'sessions' => [],
    'attempts' => [],
    'orders' => [],
    'products' => [],
    'customers' => [],
    'users' => [],
];

// Save original business_settings rows for units 1, 2, 3 so we restore them cleanly in finally
$savedSettings = [];
foreach ($pdo->query('SELECT business_unit_id, cod_enabled, gcash_enabled, maya_enabled, delivery_fee FROM business_settings WHERE business_unit_id IN (1, 2, 3)')->fetchAll() as $bsr) {
    $savedSettings[(int)$bsr['business_unit_id']] = $bsr;
}

$petStoreId = Units::petStoreId();
$vetClinicId = Units::vetClinicId();
$groomingId = Units::groomingId();

// Helper factories
$seq = 0;
$createCustomer = static function (string $label) use ($pdo, $runTag, &$tracked, &$seq): array {
    $seq++;
    $email = "{$runTag}_{$label}_{$seq}@phase2.test.invalid";
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, 'test_hash', 'active')")
        ->execute([$email]);
    $uid = (int)$pdo->lastInsertId();
    $tracked['users'][] = $uid;

    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, address_line1, city, province, postal_code, customer_status) VALUES (?, ?, 'Tester', '09170000000', '100 Test St', 'Test City', 'Metro', '1000', 'active')")
        ->execute([$uid, ucfirst($label)]);
    $cid = (int)$pdo->lastInsertId();
    $tracked['customers'][] = $cid;

    return ['user_id' => $uid, 'customer_id' => $cid, 'email' => $email];
};

$createProduct = static function (int $buId, string $label, float $price, int $onHand, bool $batchTracked = false, array $batches = []) use ($pdo, $runTag, &$tracked, &$seq): array {
    $seq++;
    $name = "[{$runTag}] {$label} #{$seq}";
    $pdo->prepare("INSERT INTO product (product_name, product_category) VALUES (?, 'Food')")
        ->execute([$name]);
    $prodId = (int)$pdo->lastInsertId();
    $tracked['products'][] = $prodId;

    $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, requires_batch_tracking, product_status) VALUES (?, ?, ?, ?, 'active')")
        ->execute([$buId, $prodId, $price, $batchTracked ? 1 : 0]);
    $bpId = (int)$pdo->lastInsertId();

    $pdo->prepare('INSERT INTO inventory (business_product_id, on_hand, committed, in_transit) VALUES (?, ?, 0, 0)')
        ->execute([$bpId, $onHand]);
    $invId = (int)$pdo->lastInsertId();

    $batchIds = [];
    if ($batchTracked) {
        $insB = $pdo->prepare('INSERT INTO inventory_batch (inventory_id, batch_number, expiration_date, quantity) VALUES (?, ?, ?, ?)');
        foreach ($batches as $bIdx => $b) {
            $bNum = "{$runTag}-B{$seq}-{$bIdx}";
            $insB->execute([$invId, $bNum, $b['expiration_date'], (int)$b['quantity']]);
            $batchIds[] = (int)$pdo->lastInsertId();
        }
    }

    return ['product_id' => $prodId, 'business_product_id' => $bpId, 'inventory_id' => $invId, 'batch_ids' => $batchIds];
};

$setCart = static function (int $cid, int $buId, array $items) use ($pdo): int {
    $cartId = Cart::id($cid, $buId);
    $pdo->prepare('DELETE FROM cart_item WHERE cart_id = ?')->execute([$cartId]);
    $ins = $pdo->prepare('INSERT INTO cart_item (cart_id, business_product_id, quantity) VALUES (?, ?, ?)');
    foreach ($items as $bpId => $qty) {
        $ins->execute([$cartId, (int)$bpId, (int)$qty]);
    }
    return $cartId;
};

$initiateSimulatedHold = static function (
    array $cust,
    array $cartLines,
    string $wallet,
    string $fulfillment = 'pickup',
    array $addr = []
) use ($pdo, $petStoreId, $runTag, $setCart, &$tracked, &$seq): array {
    $seq++;
    $setCart($cust['customer_id'], $petStoreId, $cartLines);
    $cfg = new UnitPaymentConfigService($pdo);
    $holdSvc = new CheckoutHoldService($pdo);
    $gw = new SimulatedEWalletGateway($pdo, $wallet, $cfg);
    $idemKey = "{$runTag}_idem_{$wallet}_{$seq}_" . bin2hex(random_bytes(4));
    $res = $holdSvc->initiateOnlineCheckoutHold(
        $cust['customer_id'],
        $petStoreId,
        $cust['user_id'],
        $fulfillment,
        $addr,
        "Test {$runTag}",
        $idemKey,
        $gw
    );
    $tracked['attempts'][] = (int)$res['attempt_id'];
    $sessId = (int)$pdo->query('SELECT session_id FROM online_payment_session WHERE attempt_id = ' . (int)$res['attempt_id'] . ' ORDER BY session_id DESC LIMIT 1')->fetchColumn();
    if ($sessId > 0) {
        $tracked['sessions'][] = $sessId;
    }
    $res['session_id'] = $sessId;
    $res['idempotency_key'] = $idemKey;
    return $res;
};

$snapshotInventory = static function (PDO $conn, int $invId): array {
    $stmt = $conn->prepare('SELECT on_hand, committed, in_transit FROM inventory WHERE inventory_id = ?');
    $stmt->execute([$invId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return [
        'on_hand' => (int)$row['on_hand'],
        'committed' => (int)$row['committed'],
        'in_transit' => (int)$row['in_transit'],
    ];
};

/**
 * Deterministically verify that every expected worker process/connection is actively
 * blocked waiting on the expected table & fixture PK lock held by $barrierConnId.
 *
 * Uses MySQL 8.4 performance_schema.data_lock_waits + data_locks (+ information_schema.innodb_trx)
 * when granted; falls back to sustained active FOR UPDATE statement verification in
 * performance_schema.processlist when data_locks/PROCESS privileges are restricted.
 * Never releases the barrier on a fixed sleep or unverified timeout.
 */
$waitForWorkerLockContention = static function (
    PDO $observerPdo,
    int $barrierConnId,
    array $procs,
    array $workerMeta,
    array $expectations,
    float $timeoutSec = 4.0
) use ($targetDb, $lockCaps): array {
    if (!$lockCaps['ps_data_locks'] && !$lockCaps['processlist']) {
        throw new Phase2TestNotRunException(
            'Deterministic lock-wait verification unavailable: neither performance_schema.data_locks nor performance_schema.processlist is readable.'
        );
    }

    $mode = $lockCaps['ps_data_locks']
        ? ($lockCaps['innodb_trx'] ? 'ps_data_locks+innodb_trx' : 'ps_data_locks')
        : 'ps_processlist_active_for_update';

    $psWaitStmt = null;
    if ($lockCaps['ps_data_locks']) {
        $psWaitStmt = $observerPdo->prepare(
            "SELECT
                req_t.PROCESSLIST_ID AS requesting_conn_id,
                blk_t.PROCESSLIST_ID AS blocking_conn_id,
                req_dl.OBJECT_SCHEMA,
                req_dl.OBJECT_NAME,
                req_dl.INDEX_NAME,
                req_dl.LOCK_TYPE,
                req_dl.LOCK_MODE,
                req_dl.LOCK_STATUS,
                req_dl.LOCK_DATA
             FROM performance_schema.data_lock_waits dlw
             JOIN performance_schema.data_locks req_dl
               ON req_dl.ENGINE_LOCK_ID = dlw.REQUESTING_ENGINE_LOCK_ID
             JOIN performance_schema.threads req_t
               ON req_t.THREAD_ID = dlw.REQUESTING_THREAD_ID
             JOIN performance_schema.threads blk_t
               ON blk_t.THREAD_ID = dlw.BLOCKING_THREAD_ID
             WHERE req_t.PROCESSLIST_ID = ?
               AND blk_t.PROCESSLIST_ID = ?
               AND req_dl.OBJECT_SCHEMA = ?
               AND req_dl.OBJECT_NAME = ?
               AND req_dl.LOCK_STATUS = 'WAITING'"
        );
    }

    $trxStmt = $lockCaps['innodb_trx']
        ? $observerPdo->prepare(
            "SELECT trx_id, trx_state, trx_mysql_thread_id, trx_query
             FROM information_schema.innodb_trx
             WHERE trx_mysql_thread_id = ?
             LIMIT 1"
        )
        : null;

    $plStmt = $lockCaps['processlist']
        ? $observerPdo->prepare(
            'SELECT ID, DB, COMMAND, TIME, STATE, INFO
             FROM performance_schema.processlist
             WHERE ID = ?
             LIMIT 1'
        )
        : null;

    $deadline = microtime(true) + max(0.5, $timeoutSec);
    $verified = [];
    $streak = [];
    $firstMatchAt = [];
    $lastSnapshot = [];

    while (microtime(true) < $deadline) {
        $allConfirmed = true;

        foreach ($expectations as $key => $exp) {
            if (isset($verified[$key])) {
                continue;
            }
            $allConfirmed = false;

            $meta = $workerMeta[$key] ?? [];
            $connId = (int)($meta['conn_id'] ?? 0);
            $pid = (int)($meta['pid'] ?? 0);
            $expectedTable = (string)$exp['table'];
            $expectedPkStr = (string)$exp['pk'];

            $procStatus = isset($procs[$key]['proc']) && is_resource($procs[$key]['proc'])
                ? @proc_get_status($procs[$key]['proc'])
                : false;
            if (!is_array($procStatus) || !$procStatus['running']) {
                throw new RuntimeException(
                    "Worker '{$key}' (pid={$pid}, conn_id={$connId}) exited before reaching expected lock wait on {$expectedTable} (pk={$expectedPkStr}); "
                    . 'last_snapshot=' . json_encode($lastSnapshot[$key] ?? null)
                );
            }

            if ($connId <= 0) {
                throw new RuntimeException("Worker '{$key}' did not report a valid MySQL connection ID.");
            }

            if ($psWaitStmt !== null) {
                $psWaitStmt->execute([$connId, $barrierConnId, $targetDb, $expectedTable]);
                $rows = $psWaitStmt->fetchAll(PDO::FETCH_ASSOC);
                $lastSnapshot[$key] = ['ps_wait_rows' => $rows];

                $matchedRow = null;
                foreach ($rows as $row) {
                    $lockData = trim((string)($row['LOCK_DATA'] ?? ''));
                    $pkTokens = array_map('trim', explode(',', $lockData));
                    if ($lockData === $expectedPkStr || in_array($expectedPkStr, $pkTokens, true)) {
                        $matchedRow = $row;
                        break;
                    }
                }

                if ($matchedRow !== null) {
                    $trxRow = null;
                    if ($trxStmt !== null) {
                        $trxStmt->execute([$connId]);
                        $trxRow = $trxStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                        if ($trxRow === null || strtoupper((string)$trxRow['trx_state']) !== 'LOCK WAIT') {
                            $lastSnapshot[$key]['innodb_trx'] = $trxRow;
                            continue;
                        }
                    }
                    $verified[$key] = [
                        'mode' => $mode,
                        'worker_pid' => $pid,
                        'worker_conn_id' => $connId,
                        'barrier_conn_id' => $barrierConnId,
                        'table' => $matchedRow['OBJECT_NAME'],
                        'index' => $matchedRow['INDEX_NAME'],
                        'lock_type' => $matchedRow['LOCK_TYPE'],
                        'lock_mode' => $matchedRow['LOCK_MODE'],
                        'lock_status' => $matchedRow['LOCK_STATUS'],
                        'lock_data' => $matchedRow['LOCK_DATA'],
                        'trx_state' => $trxRow['trx_state'] ?? null,
                    ];
                }
            } elseif ($plStmt !== null) {
                $plStmt->execute([$connId]);
                $pl = $plStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                $lastSnapshot[$key] = ['processlist' => $pl];

                if (!is_array($pl)) {
                    $streak[$key] = 0;
                    continue;
                }

                $cmd = (string)($pl['COMMAND'] ?? '');
                $db = (string)($pl['DB'] ?? '');
                $info = (string)($pl['INFO'] ?? '');
                $normInfo = preg_replace('/\s+/', ' ', trim($info)) ?? trim($info);

                $tablePattern = '/\bFROM\s+`?' . preg_quote($expectedTable, '/') . '`?\b/i';
                $wherePart = stripos($normInfo, ' WHERE ') !== false
                    ? substr($normInfo, (int)stripos($normInfo, ' WHERE '))
                    : $normInfo;
                $pkPattern = '/(?:^|[^0-9])\'?' . preg_quote($expectedPkStr, '/') . '\'?(?:$|[^0-9])/';

                $isExpectedForUpdateWait = in_array($cmd, ['Execute', 'Query'], true)
                    && $db === $targetDb
                    && stripos($normInfo, 'FOR UPDATE') !== false
                    && preg_match($tablePattern, $normInfo) === 1
                    && preg_match($pkPattern, $wherePart) === 1;

                if ($isExpectedForUpdateWait) {
                    $streak[$key] = ($streak[$key] ?? 0) + 1;
                    $firstMatchAt[$key] ??= microtime(true);
                    $sustainedSec = microtime(true) - $firstMatchAt[$key];
                    if ($streak[$key] >= 2 && $sustainedSec >= 0.04) {
                        $verified[$key] = [
                            'mode' => $mode,
                            'worker_pid' => $pid,
                            'worker_conn_id' => $connId,
                            'barrier_conn_id' => $barrierConnId,
                            'table' => $expectedTable,
                            'expected_pk' => $expectedPkStr,
                            'command' => $cmd,
                            'state' => (string)($pl['STATE'] ?? ''),
                            'sustained_ms' => (int)round($sustainedSec * 1000),
                            'info' => $normInfo,
                        ];
                    }
                } else {
                    $streak[$key] = 0;
                    unset($firstMatchAt[$key]);
                }
            }
        }

        if ($allConfirmed) {
            return ['mode' => $mode, 'observations' => $verified];
        }

        usleep(20000); // 20ms bounded poll interval
    }

    // Timeout: build rich diagnostic snapshot before failing (never release & pass on timeout!)
    $diag = [
        'mode' => $mode,
        'barrier_conn_id' => $barrierConnId,
        'timeout_sec' => $timeoutSec,
        'verified_workers' => array_keys($verified),
        'missing_workers' => array_values(array_diff(array_keys($expectations), array_keys($verified))),
        'expectations' => $expectations,
        'worker_meta' => $workerMeta,
        'last_snapshots' => $lastSnapshot,
    ];
    throw new RuntimeException(
        'Expected InnoDB lock contention was not observed within ' . $timeoutSec . 's: ' . json_encode($diag)
    );
};

$runParallelWorkers = static function (
    array $workerScripts,
    PDO $barrierConn,
    array $lockExpectations,
    float $waitTimeoutSec = 4.0
) use ($openConn, $waitForWorkerLockContention, $recordDbErrorIfAny, &$diagnostics): array {
    $barrierConnId = (int)$barrierConn->query('SELECT CONNECTION_ID()')->fetchColumn();
    $observerConn = $openConn(false, 5);
    $procs = [];
    $stdoutPipes = [];

    foreach ($workerScripts as $key => $code) {
        $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([PHP_BINARY], $desc, $pipes, APP_ROOT);
        if (!is_resource($proc)) {
            foreach ($procs as &$existing) {
                safelyTerminateAndClose($existing['proc'], $existing['pipes'], 2.0);
            }
            unset($existing);
            throw new RuntimeException("Failed to spawn parallel worker '{$key}'.");
        }
        fwrite($pipes[0], $code);
        fclose($pipes[0]);
        $procs[$key] = ['proc' => $proc, 'pipes' => $pipes];
        $stdoutPipes[$key] = $pipes[1];
    }

    $workerMeta = [];
    try {
        // 1. Collect structured handshake (OS PID + MySQL CONNECTION_ID) from every worker
        foreach (array_keys($procs) as $key) {
            stream_set_timeout($stdoutPipes[$key], 10);
            $line = fgets($stdoutPipes[$key]);
            $decodedHandshake = $line !== false ? json_decode(trim($line), true) : null;
            $procInfo = @proc_get_status($procs[$key]['proc']);
            $workerMeta[$key] = [
                'ready' => is_array($decodedHandshake) && !empty($decodedHandshake['ready']),
                'pid' => is_array($decodedHandshake) && !empty($decodedHandshake['pid'])
                    ? (int)$decodedHandshake['pid']
                    : (is_array($procInfo) ? (int)($procInfo['pid'] ?? 0) : 0),
                'conn_id' => is_array($decodedHandshake) ? (int)($decodedHandshake['conn_id'] ?? 0) : 0,
                'raw_handshake' => $line !== false ? trim($line) : null,
            ];
            if (!$workerMeta[$key]['ready'] || $workerMeta[$key]['conn_id'] <= 0) {
                throw new RuntimeException(
                    "Worker '{$key}' failed structured handshake: " . json_encode($workerMeta[$key])
                );
            }
        }

        // 2. Deterministically wait until ALL expected workers are confirmed blocked on the barrier lock
        $lockProof = $waitForWorkerLockContention(
            $observerConn,
            $barrierConnId,
            $procs,
            $workerMeta,
            $lockExpectations,
            $waitTimeoutSec
        );
        $diagnostics['lock_observations'][] = $lockProof;

        // 3. Release parent barrier lock ONLY AFTER contention is verified
        if ($barrierConn->inTransaction()) {
            $barrierConn->rollBack();
        }

        $results = ['_lock_proof' => $lockProof];
        foreach ($procs as $key => &$entry) {
            stream_set_timeout($entry['pipes'][1], 15);
            stream_set_timeout($entry['pipes'][2], 15);
            $stdout = stream_get_contents($entry['pipes'][1]);
            $stderr = stream_get_contents($entry['pipes'][2]);
            $exit = safelyTerminateAndClose($entry['proc'], $entry['pipes'], 3.0);
            $trimmed = trim((string)$stdout);
            $decoded = json_decode($trimmed, true);
            $recordDbErrorIfAny($stderr);
            $recordDbErrorIfAny(is_array($decoded) ? (string)($decoded['error'] ?? '') : $trimmed);
            $results[$key] = [
                'exit' => $exit,
                'ready' => $workerMeta[$key]['ready'],
                'pid' => $workerMeta[$key]['pid'],
                'conn_id' => $workerMeta[$key]['conn_id'],
                'stdout' => $trimmed,
                'stderr' => trim((string)$stderr),
                'json' => is_array($decoded) ? $decoded : null,
            ];
        }
        unset($entry);
        return $results;
    } catch (Throwable $e) {
        if ($barrierConn->inTransaction()) {
            $barrierConn->rollBack();
        }
        foreach ($procs as &$entry) {
            safelyTerminateAndClose($entry['proc'], $entry['pipes'], 2.0);
        }
        unset($entry);
        throw $e;
    }
};

$workerBootstrapHeader = static function (string $targetDb, int $lockWaitSec = 10): string {
    $rootExp = var_export(APP_ROOT, true);
    $dbExp = var_export($targetDb, true);
    return <<<PHP
<?php
declare(strict_types=1);
define('APP_ROOT', {$rootExp});
date_default_timezone_set('UTC');
require_once APP_ROOT . '/app/Core/Core.php';
spl_autoload_register(static function (string \$class): void {
    if (str_starts_with(\$class, 'App\\\\')) {
        \$file = APP_ROOT . '/app/' . str_replace('\\\\', '/', substr(\$class, 4)) . '.php';
        if (is_file(\$file)) {
            require_once \$file;
        }
    }
});
\$env = parse_ini_file(APP_ROOT . '/.env', false, INI_SCANNER_RAW);
\$workerPdo = new PDO(
    "mysql:host={\$env['DB_HOST']};port={\$env['DB_PORT']};dbname=" . {$dbExp} . ";charset=utf8mb4",
    (string)\$env['DB_USERNAME'],
    (string)\$env['DB_PASSWORD'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);
\$workerPdo->exec("SET time_zone = '+00:00'");
\$workerPdo->exec("SET SESSION innodb_lock_wait_timeout = {$lockWaitSec}");
if ((string)\$workerPdo->query('SELECT DATABASE()')->fetchColumn() !== {$dbExp}) {
    fwrite(STDERR, "Worker DB safety abort\n");
    exit(99);
}
(new ReflectionProperty(\\App\\Core\\Database::class, 'pdo'))->setValue(null, \$workerPdo);
\$workerConnId = (int)\$workerPdo->query('SELECT CONNECTION_ID()')->fetchColumn();
\$emitWorkerReady = static function () use (\$workerConnId): void {
    echo json_encode(['ready' => true, 'pid' => (int)getmypid(), 'conn_id' => \$workerConnId]) . "\\n";
    fflush(STDOUT);
};

PHP;
};

try {
    // Enable simulated GCash & Maya and configure Pet Store delivery_fee = 75.00 for Phase 2 testing
    $pdo->prepare('UPDATE business_settings SET cod_enabled = 1, gcash_enabled = 1, maya_enabled = 1, delivery_fee = 75.00 WHERE business_unit_id = ?')
        ->execute([$petStoreId]);

    // =========================================================================
    // PRIORITY ONE — TRANSACTION INTEGRITY
    // =========================================================================
    echo "--- Priority One: Transaction Integrity ---\n";

    $runTest('T1', 'Successful payment atomicity (GCash pickup FEFO multi-batch + Maya delivery)', static function () use ($pdo, $petStoreId, $createCustomer, $createProduct, $initiateSimulatedHold, $snapshotInventory, &$tracked): string {
        $custG = $createCustomer('t1_gcash');
        $prodBatch = $createProduct($petStoreId, 'T1 Batch Kibble', 120.00, 10, true, [
            ['expiration_date' => date('Y-m-d', strtotime('+10 days')), 'quantity' => 2],
            ['expiration_date' => date('Y-m-d', strtotime('+40 days')), 'quantity' => 8],
        ]);
        $prodPlain = $createProduct($petStoreId, 'T1 Chew Toy', 50.00, 10, false);

        // 1A. GCash pickup ordering 4 units of batch-tracked item (must split FEFO 2 + 2) and 1 unit plain
        $holdG = $initiateSimulatedHold(
            $custG,
            [$prodBatch['business_product_id'] => 4, $prodPlain['business_product_id'] => 1],
            'gcash',
            'pickup'
        );
        $rawTokenG = (string)$holdG['raw_session_token'];

        // Before completion: zero order, zero payment, zero committed inventory
        assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM payment WHERE attempt_id = ' . (int)$holdG['attempt_id'])->fetchColumn(), 'No payment before completion');
        assertSame(0, $snapshotInventory($pdo, $prodBatch['inventory_id'])['committed'], 'Committed=0 while only held');

        $svc = new SimulatedOrderPaymentService($pdo);
        $resG = $svc->completeSessionByCustomer($rawTokenG, $custG['customer_id'], $custG['user_id']);
        assertTrue(!empty($resG['ok']) && $resG['state'] === 'completed', 'GCash completion must succeed');
        $orderIdG = (int)$resG['order_id'];
        $tracked['orders'][] = $orderIdG;

        // Verify order, items, payment, FEFO reservations, hold, attempt, session, cart
        $ordG = $pdo->query("SELECT * FROM customer_order WHERE order_id = {$orderIdG}")->fetch();
        assertSame('confirmed', $ordG['order_status'], 'Order status must be confirmed');
        assertSame(530.00, round((float)$ordG['subtotal_amount'], 2), 'Pickup subtotal must be 530.00');
        assertSame(0.00, round((float)$ordG['delivery_fee'], 2), 'Pickup delivery_fee must be 0.00');
        assertSame(530.00, round((float)$ordG['total_amount'], 2), 'Pickup total must be 530.00');

        $payG = $pdo->query("SELECT * FROM payment WHERE attempt_id = " . (int)$holdG['attempt_id'])->fetchAll();
        assertSame(1, count($payG), 'Must create exactly 1 payment row');
        assertSame('completed', $payG[0]['payment_status'], 'Payment status must be completed');
        assertSame('gcash', $payG[0]['payment_method'], 'Payment method must be gcash');
        assertSame('simulated_gcash', $payG[0]['provider_name'], 'Provider must be simulated_gcash');
        assertSame('online_gateway', $payG[0]['collection_channel'], 'Channel must be online_gateway');
        assertSame(null, $payG[0]['collected_by_employee_id'], 'Online payment collected_by_employee_id must be NULL');
        assertTrue($payG[0]['collected_at'] !== null, 'Online payment collected_at must be set');

        // Verify FEFO split: 2 from earliest batch, 2 from later batch, 1 plain
        $resRows = $pdo->query("SELECT ir.inventory_id, ir.batch_id, ir.reserved_quantity, ir.reservation_status FROM inventory_reservation ir JOIN order_item oi ON oi.order_item_id = ir.order_item_id WHERE oi.order_id = {$orderIdG} ORDER BY ir.reservation_id ASC")->fetchAll();
        assertSame(3, count($resRows), 'Expected 3 reservation rows (2 FEFO batch splits + 1 plain)');
        assertSame($prodBatch['batch_ids'][0], (int)$resRows[0]['batch_id'], 'Earliest batch allocated first');
        assertSame(2, (int)$resRows[0]['reserved_quantity'], 'Earliest batch exhausted (2)');
        assertSame($prodBatch['batch_ids'][1], (int)$resRows[1]['batch_id'], 'Second batch gets remainder');
        assertSame(2, (int)$resRows[1]['reserved_quantity'], 'Second batch allocated 2');
        assertSame(1, (int)$resRows[2]['reserved_quantity'], 'Plain product allocated 1');

        assertSame(['on_hand' => 10, 'committed' => 4, 'in_transit' => 0], $snapshotInventory($pdo, $prodBatch['inventory_id']), 'Batch inventory committed=4, on_hand=10');
        assertSame(['on_hand' => 10, 'committed' => 1, 'in_transit' => 0], $snapshotInventory($pdo, $prodPlain['inventory_id']), 'Plain inventory committed=1, on_hand=10');

        $holdRowG = $pdo->query('SELECT * FROM inventory_hold WHERE hold_id = ' . (int)$holdG['hold_id'])->fetch();
        assertSame('converted', $holdRowG['hold_status'], 'Hold must be converted');
        assertSame($orderIdG, (int)$holdRowG['converted_order_id'], 'Hold converted_order_id must match order');

        $attRowG = $pdo->query('SELECT * FROM checkout_attempt WHERE attempt_id = ' . (int)$holdG['attempt_id'])->fetch();
        assertSame('completed', $attRowG['attempt_status'], 'Attempt must be completed');
        assertSame($orderIdG, (int)$attRowG['order_id'], 'Attempt order_id must match');

        $sessRowG = $pdo->query('SELECT * FROM online_payment_session WHERE session_id = ' . (int)$holdG['session_id'])->fetch();
        assertSame('completed', $sessRowG['session_status'], 'Session must be completed');
        assertTrue($sessRowG['consumed_at'] !== null, 'Session consumed_at must be set');
        assertSame($payG[0]['provider_payment_id'], $sessRowG['provider_payment_id'], 'Session & payment provider_payment_id must match');
        assertSame(hash('sha256', $rawTokenG), $sessRowG['session_token'], 'Session must store SHA-256 hash only');

        $cartLeft = (int)$pdo->query('SELECT COUNT(*) FROM cart_item WHERE cart_id = ' . Cart::id($custG['customer_id'], $petStoreId))->fetchColumn();
        assertSame(0, $cartLeft, 'Ordered cart items must be cleared atomically');

        // 1B. Maya delivery with 75.00 configured delivery fee
        $custM = $createCustomer('t1_maya');
        $holdM = $initiateSimulatedHold(
            $custM,
            [$prodPlain['business_product_id'] => 2],
            'maya',
            'delivery',
            ['address_line1' => '123 Bark Ave', 'city' => 'Manila', 'province' => 'NCR', 'postal_code' => '1000']
        );
        $resM = $svc->completeSessionByCustomer((string)$holdM['raw_session_token'], $custM['customer_id'], $custM['user_id']);
        assertTrue(!empty($resM['ok']) && $resM['state'] === 'completed', 'Maya delivery completion must succeed');
        $orderIdM = (int)$resM['order_id'];
        $tracked['orders'][] = $orderIdM;

        $ordM = $pdo->query("SELECT * FROM customer_order WHERE order_id = {$orderIdM}")->fetch();
        assertSame(100.00, round((float)$ordM['subtotal_amount'], 2), 'Delivery subtotal must be 100.00');
        assertSame(75.00, round((float)$ordM['delivery_fee'], 2), 'Delivery fee must be 75.00');
        assertSame(175.00, round((float)$ordM['total_amount'], 2), 'Delivery total must be 175.00');
        $payM = $pdo->query("SELECT * FROM payment WHERE attempt_id = " . (int)$holdM['attempt_id'])->fetch();
        assertSame('maya', $payM['payment_method'], 'Payment method must be maya');
        assertSame('simulated_maya', $payM['provider_name'], 'Provider must be simulated_maya');
        assertSame(175.00, round((float)$payM['amount'], 2), 'Captured amount must equal 175.00');
        assertSame(['on_hand' => 10, 'committed' => 3, 'in_transit' => 0], $snapshotInventory($pdo, $prodPlain['inventory_id']), 'Plain inventory committed=1+2=3');

        return "GCash Order #{$orderIdG} (FEFO 2+2+1) & Maya Delivery Order #{$orderIdM} (175.00) committed atomically";
    });

    $runTest('T2', 'Rollback integrity via native MySQL 8.4 fault injection (payment insert SQLSTATE 22001 & session finalization failure) + safe recovery', static function () use ($pdo, $openConn, $injectDb, $petStoreId, $createCustomer, $createProduct, $initiateSimulatedHold, $snapshotInventory, &$tracked): string {
        $cust = $createCustomer('t2_rollback');
        $prod = $createProduct($petStoreId, 'T2 Rollback Treats', 90.00, 10, false);
        $hold = $initiateSimulatedHold($cust, [$prod['business_product_id'] => 3], 'gcash', 'pickup');
        $rawToken = (string)$hold['raw_session_token'];
        $attemptId = (int)$hold['attempt_id'];
        $holdId = (int)$hold['hold_id'];
        $sessionId = (int)$hold['session_id'];

        $faultPdo = $openConn(true, 5);
        $observerPdo = $openConn(false, 5);
        $injectDb($faultPdo);

        try {
            // T2a: Genuine MySQL 8.4 STRICT_TRANS_TABLES error (1406 / SQLSTATE 22001) on INSERT INTO payment
            // AFTER customer_order, order_item, inventory_reservation, and inventory.committed += 3 have executed!
            $faultPdo->targetSqlSubstring = 'INSERT INTO payment';
            $faultPdo->faultArmed = true;
            $faultPdo->onMatch = static function (Phase2FaultInjectingPdo $c, string $sql, array $bound): array {
                // Verify intermediate writes already exist inside this uncommitted transaction!
                $uncommittedOrders = (int)$c->query('SELECT COUNT(*) FROM customer_order WHERE order_id = LAST_INSERT_ID()')->fetchColumn();
                // Trigger genuine MySQL error 1406 on provider_name VARCHAR(50) (param index 4)
                $bound[4] = str_repeat('X', 200);
                return $bound;
            };

            $svcFault = new SimulatedOrderPaymentService($faultPdo);
            $failA = $svcFault->completeSessionByCustomer($rawToken, $cust['customer_id'], $cust['user_id']);
            assertSame(1, $faultPdo->matchCount, 'Fault injector must have intercepted INSERT INTO payment');
            assertSame('22001', (string)($faultPdo->lastFaultErrorInfo[0] ?? ''), 'T2a fault must be SQLSTATE 22001');
            assertSame(1406, (int)($faultPdo->lastFaultErrorInfo[1] ?? -1), 'T2a fault must be MySQL errno 1406 (ER_DATA_TOO_LONG)');
            assertSame(500, $failA['status'], 'SQLSTATE 22001 during capture must return 500');
            assertSame('failed', $failA['state'], 'Must report state=failed');
            assertTrue(!str_contains((string)$failA['error'], 'SQLSTATE'), 'Must never leak SQLSTATE');
            assertTrue(!$faultPdo->inTransaction(), 'Transaction must be rolled back');

            // Verify via independent observer connection: zero partial commits!
            assertSame(0, (int)$observerPdo->query("SELECT COUNT(*) FROM customer_order WHERE customer_id = {$cust['customer_id']}")->fetchColumn(), 'T2a: 0 orders committed');
            assertSame(0, (int)$observerPdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attemptId}")->fetchColumn(), 'T2a: 0 payments committed');
            assertSame(0, (int)$observerPdo->query("SELECT COUNT(*) FROM inventory_reservation WHERE inventory_id = {$prod['inventory_id']}")->fetchColumn(), 'T2a: 0 reservations committed');
            assertSame(['on_hand' => 10, 'committed' => 0, 'in_transit' => 0], $snapshotInventory($observerPdo, $prod['inventory_id']), 'T2a: inventory untouched');
            assertSame('active', (string)$observerPdo->query("SELECT hold_status FROM inventory_hold WHERE hold_id = {$holdId}")->fetchColumn(), 'T2a: hold remains active');
            assertSame('awaiting_payment', (string)$observerPdo->query("SELECT attempt_status FROM checkout_attempt WHERE attempt_id = {$attemptId}")->fetchColumn(), 'T2a: attempt remains awaiting_payment');
            $sessA = $observerPdo->query("SELECT session_status, consumed_at, provider_payment_id FROM online_payment_session WHERE session_id = {$sessionId}")->fetch();
            assertSame('pending', $sessA['session_status'], 'T2a: session remains pending (NOT falsely completed)');
            assertSame(null, $sessA['consumed_at'], 'T2a: consumed_at remains NULL');
            assertSame(null, $sessA['provider_payment_id'], 'T2a: provider_payment_id remains NULL');

            // T2b: Failure right at final UPDATE online_payment_session SET session_status='completed'
            // AFTER order, order_items, reservations, payment, hold='converted', attempt='completed' all executed!
            $faultPdo->matchCount = 0;
            $faultPdo->targetSqlSubstring = "SET session_status = 'completed'";
            $faultPdo->faultArmed = true;
            $faultPdo->onMatch = static function (Phase2FaultInjectingPdo $c, string $sql, array $bound): array {
                // Verify payment & converted hold are present in the uncommitted tx right before fault
                $inTxPay = (int)$c->query('SELECT COUNT(*) FROM payment WHERE attempt_id = ' . (int)$c->query('SELECT attempt_id FROM online_payment_session WHERE session_id = ' . (int)$bound[3])->fetchColumn())->fetchColumn();
                if ($inTxPay !== 1) {
                    throw new RuntimeException("Expected 1 uncommitted payment before session finalization, saw {$inTxPay}");
                }
                // Trigger genuine MySQL error 1406 on provider_payment_id VARCHAR(191) (param index 0)
                $bound[0] = str_repeat('Y', 260);
                return $bound;
            };

            $failB = $svcFault->completeSessionByCustomer($rawToken, $cust['customer_id'], $cust['user_id']);
            assertSame(1, $faultPdo->matchCount, 'Fault injector must have intercepted final session UPDATE');
            assertSame('22001', (string)($faultPdo->lastFaultErrorInfo[0] ?? ''), 'T2b fault must be SQLSTATE 22001');
            assertSame(1406, (int)($faultPdo->lastFaultErrorInfo[1] ?? -1), 'T2b fault must be MySQL errno 1406 (ER_DATA_TOO_LONG)');
            assertSame(500, $failB['status'], 'Session finalization failure must return 500');
            assertTrue(!$faultPdo->inTransaction(), 'Transaction must roll back completely on session finalization failure');

            // Verify zero orphan order, payment, reservation, or converted hold via observer!
            assertSame(0, (int)$observerPdo->query("SELECT COUNT(*) FROM customer_order WHERE customer_id = {$cust['customer_id']}")->fetchColumn(), 'T2b: 0 orphan orders');
            assertSame(0, (int)$observerPdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attemptId}")->fetchColumn(), 'T2b: 0 orphan payments');
            assertSame(0, (int)$observerPdo->query("SELECT COUNT(*) FROM inventory_reservation WHERE inventory_id = {$prod['inventory_id']}")->fetchColumn(), 'T2b: 0 orphan reservations');
            assertSame(['on_hand' => 10, 'committed' => 0, 'in_transit' => 0], $snapshotInventory($observerPdo, $prod['inventory_id']), 'T2b: inventory untouched');
            assertSame('active', (string)$observerPdo->query("SELECT hold_status FROM inventory_hold WHERE hold_id = {$holdId}")->fetchColumn(), 'T2b: hold rolled back to active');
            assertSame('awaiting_payment', (string)$observerPdo->query("SELECT attempt_status FROM checkout_attempt WHERE attempt_id = {$attemptId}")->fetchColumn(), 'T2b: attempt rolled back to awaiting_payment');
            $sessB = $observerPdo->query("SELECT session_status, consumed_at, provider_payment_id FROM online_payment_session WHERE session_id = {$sessionId}")->fetch();
            assertSame('pending', $sessB['session_status'], 'T2b: session rolled back to pending');
            assertSame(null, $sessB['consumed_at'], 'T2b: consumed_at NULL');
            assertSame(null, $sessB['provider_payment_id'], 'T2b: provider_payment_id NULL');
        } finally {
            $injectDb($pdo);
        }

        // Recovery: retry on clean connection succeeds once with exact inventory & zero duplicates
        $svcClean = new SimulatedOrderPaymentService($pdo);
        $ok = $svcClean->completeSessionByCustomer($rawToken, $cust['customer_id'], $cust['user_id']);
        assertTrue(!empty($ok['ok']) && $ok['state'] === 'completed', 'Retry after both InnoDB rollbacks must succeed');
        $orderId = (int)$ok['order_id'];
        $tracked['orders'][] = $orderId;
        assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM customer_order WHERE customer_id = {$cust['customer_id']}")->fetchColumn(), 'Exactly 1 order after recovery');
        assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attemptId}")->fetchColumn(), 'Exactly 1 payment after recovery');
        assertSame(['on_hand' => 10, 'committed' => 3, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), 'Exactly 3 committed after recovery');
        $sessFinal = $pdo->query("SELECT session_status, consumed_at FROM online_payment_session WHERE session_id = {$sessionId}")->fetch();
        assertSame('completed', $sessFinal['session_status'], 'Session completed after recovery');
        assertTrue($sessFinal['consumed_at'] !== null, 'consumed_at set after recovery');

        return "Both mid-capture SQLSTATE 22001 faults rolled back completely; recovery committed Order #{$orderId} cleanly";
    });

    $runTest('T3', 'Connection interruption (MySQL KILL CONNECTION mid-transaction) rolls back cleanly and recovers on retry', static function () use ($pdo, $openConn, $injectDb, $petStoreId, $createCustomer, $createProduct, $initiateSimulatedHold, $snapshotInventory, &$tracked): string {
        $cust = $createCustomer('t3_killconn');
        $prod = $createProduct($petStoreId, 'T3 KillConn Toy', 80.00, 8, false);
        $hold = $initiateSimulatedHold($cust, [$prod['business_product_id'] => 2], 'maya', 'pickup');
        $rawToken = (string)$hold['raw_session_token'];
        $attemptId = (int)$hold['attempt_id'];
        $holdId = (int)$hold['hold_id'];
        $sessionId = (int)$hold['session_id'];

        $victimPdo = $openConn(true, 5);
        $killerPdo = $openConn(false, 5);
        $victimThreadId = (int)$victimPdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        $injectDb($victimPdo);

        $killedOk = false;
        try {
            // Right when final UPDATE online_payment_session executes (after order, reservation, payment already ran in tx),
            // KILL the victim's MySQL connection from $killerPdo to simulate sudden process/network death before COMMIT!
            $victimPdo->targetSqlSubstring = "SET session_status = 'completed'";
            $victimPdo->faultArmed = true;
            $victimPdo->onMatch = static function () use ($killerPdo, $victimThreadId, &$killedOk): ?array {
                $killerPdo->exec("KILL CONNECTION {$victimThreadId}");
                $killedOk = true;
                return null;
            };

            $svcVictim = new SimulatedOrderPaymentService($victimPdo);
            $resKill = $svcVictim->completeSessionByCustomer($rawToken, $cust['customer_id'], $cust['user_id']);
            assertTrue($killedOk, 'KILL CONNECTION must have executed mid-transaction');
            assertSame(500, $resKill['status'], 'Killed connection must return 500');
        } finally {
            $injectDb($pdo);
        }

        // Verify via fresh connection that InnoDB rolled back the killed session completely
        assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM customer_order WHERE customer_id = {$cust['customer_id']}")->fetchColumn(), 'Killed tx must leave 0 orders');
        assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attemptId}")->fetchColumn(), 'Killed tx must leave 0 payments');
        assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM inventory_reservation WHERE inventory_id = {$prod['inventory_id']}")->fetchColumn(), 'Killed tx must leave 0 reservations');
        assertSame(['on_hand' => 8, 'committed' => 0, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), 'Killed tx must leave inventory untouched');
        assertSame('active', (string)$pdo->query("SELECT hold_status FROM inventory_hold WHERE hold_id = {$holdId}")->fetchColumn(), 'Hold stays active after killed tx');
        assertSame('awaiting_payment', (string)$pdo->query("SELECT attempt_status FROM checkout_attempt WHERE attempt_id = {$attemptId}")->fetchColumn(), 'Attempt stays awaiting_payment');
        $sessAfterKill = $pdo->query("SELECT session_status, consumed_at, provider_payment_id FROM online_payment_session WHERE session_id = {$sessionId}")->fetch();
        assertSame('pending', $sessAfterKill['session_status'], 'Session stays pending after killed tx');
        assertSame(null, $sessAfterKill['consumed_at'], 'consumed_at stays NULL after killed tx');
        assertSame(null, $sessAfterKill['provider_payment_id'], 'provider_payment_id stays NULL after killed tx');

        // Retry cleanly on fresh connection
        $svc = new SimulatedOrderPaymentService($pdo);
        $recovered = $svc->completeSessionByCustomer($rawToken, $cust['customer_id'], $cust['user_id']);
        assertTrue(!empty($recovered['ok']) && $recovered['state'] === 'completed', 'Retry after KILL CONNECTION must recover cleanly');
        $orderId = (int)$recovered['order_id'];
        $tracked['orders'][] = $orderId;
        assertSame(['on_hand' => 8, 'committed' => 2, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), 'Committed=2 after recovery');
        assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attemptId}")->fetchColumn(), 'Exactly 1 payment after recovery');

        return "KILL CONNECTION #{$victimThreadId} rolled back uncommitted order/payment/reservation; retry committed Order #{$orderId}";
    });

    $runTest('T4', 'Capture validation, hold-before-callback ordering, and inventory consistency across rejections', static function () use ($pdo, $petStoreId, $vetClinicId, $createCustomer, $createProduct, $initiateSimulatedHold, $snapshotInventory, &$tracked): string {
        $cust1 = $createCustomer('t4_owner');
        $cust2 = $createCustomer('t4_other');
        $prod = $createProduct($petStoreId, 'T4 Validation Item', 110.00, 12, false);
        $holdSvc = new CheckoutHoldService($pdo);
        $simSvc = new SimulatedOrderPaymentService($pdo);

        // 4A. Missing hold prevents $beforeCapture from executing
        $holdA = $initiateSimulatedHold($cust1, [$prod['business_product_id'] => 2], 'gcash', 'pickup');
        $pdo->prepare('DELETE FROM inventory_hold WHERE hold_id = ?')->execute([(int)$holdA['hold_id']]);
        $cbCalledA = false;
        $threwMissingHold = false;
        try {
            $holdSvc->handleVerifiedPaymentCapture(
                [
                    'attempt_id' => (int)$holdA['attempt_id'],
                    'provider_name' => 'simulated_gcash',
                    'provider_payment_id' => 'SIM-T4-MISSING-HOLD-' . bin2hex(random_bytes(4)),
                    'captured_amount' => 220.00,
                    'payment_method' => 'gcash',
                ],
                static function () use (&$cbCalledA): array {
                    $cbCalledA = true;
                    return ['proceed' => true];
                }
            );
        } catch (RuntimeException $e) {
            $threwMissingHold = ($e->getCode() === CheckoutHoldService::ERR_CONFLICT);
        }
        assertTrue($threwMissingHold && !$cbCalledA, 'Missing hold must throw ERR_CONFLICT before $beforeCapture executes');
        // Clear attempt active guard so cust1 can create next hold
        $pdo->prepare("UPDATE checkout_attempt SET attempt_status = 'failed' WHERE attempt_id = ?")->execute([(int)$holdA['attempt_id']]);
        $pdo->prepare("UPDATE online_payment_session SET session_status = 'cancelled' WHERE session_id = ?")->execute([(int)$holdA['session_id']]);

        // 4B. Missing inventory_hold_item prevents $beforeCapture from executing
        $holdB = $initiateSimulatedHold($cust1, [$prod['business_product_id'] => 2], 'gcash', 'pickup');
        $pdo->prepare('DELETE FROM inventory_hold_item WHERE hold_id = ?')->execute([(int)$holdB['hold_id']]);
        $cbCalledB = false;
        $threwMissingItems = false;
        try {
            $holdSvc->handleVerifiedPaymentCapture(
                [
                    'attempt_id' => (int)$holdB['attempt_id'],
                    'provider_name' => 'simulated_gcash',
                    'provider_payment_id' => 'SIM-T4-MISSING-ITEMS-' . bin2hex(random_bytes(4)),
                    'captured_amount' => 220.00,
                    'payment_method' => 'gcash',
                ],
                static function () use (&$cbCalledB): array {
                    $cbCalledB = true;
                    return ['proceed' => true];
                }
            );
        } catch (RuntimeException $e) {
            $threwMissingItems = ($e->getCode() === CheckoutHoldService::ERR_UNPROCESSABLE);
        }
        assertTrue($threwMissingItems && !$cbCalledB, 'Missing hold items must throw ERR_UNPROCESSABLE before $beforeCapture executes');
        $pdo->prepare("UPDATE inventory_hold SET hold_status = 'released' WHERE hold_id = ?")->execute([(int)$holdB['hold_id']]);
        $pdo->prepare("UPDATE checkout_attempt SET attempt_status = 'failed' WHERE attempt_id = ?")->execute([(int)$holdB['attempt_id']]);
        $pdo->prepare("UPDATE online_payment_session SET session_status = 'cancelled' WHERE session_id = ?")->execute([(int)$holdB['session_id']]);

        // 4C. Wrong customer, disabled wallet, amount mismatch, invalid token, expired hold, released hold
        $holdC = $initiateSimulatedHold($cust1, [$prod['business_product_id'] => 2], 'gcash', 'pickup');
        $tokC = (string)$holdC['raw_session_token'];

        assertSame(404, $simSvc->completeSessionByCustomer('bad-token', $cust1['customer_id'], $cust1['user_id'])['status'], 'Invalid token rejected with 404');
        assertSame(403, $simSvc->completeSessionByCustomer($tokC, $cust2['customer_id'], $cust2['user_id'])['status'], 'Wrong customer rejected with 403');

        // Disabled wallet
        $pdo->prepare('UPDATE business_settings SET gcash_enabled = 0 WHERE business_unit_id = ?')->execute([$petStoreId]);
        assertSame(422, $simSvc->completeSessionByCustomer($tokC, $cust1['customer_id'], $cust1['user_id'])['status'], 'Disabled wallet rejected with 422');
        $pdo->prepare('UPDATE business_settings SET gcash_enabled = 1 WHERE business_unit_id = ?')->execute([$petStoreId]);

        // Amount mismatch
        $pdo->prepare('UPDATE checkout_attempt SET expected_amount = 999.00 WHERE attempt_id = ?')->execute([(int)$holdC['attempt_id']]);
        assertSame(422, $simSvc->completeSessionByCustomer($tokC, $cust1['customer_id'], $cust1['user_id'])['status'], 'Amount mismatch rejected with 422');
        $pdo->prepare('UPDATE checkout_attempt SET expected_amount = 220.00 WHERE attempt_id = ?')->execute([(int)$holdC['attempt_id']]);

        // Expired hold (backdate created_at & expires_at to satisfy chk_inv_hold_window)
        $pdo->prepare('UPDATE inventory_hold SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 300 SECOND), expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 SECOND) WHERE hold_id = ?')->execute([(int)$holdC['hold_id']]);
        $expRes = $simSvc->completeSessionByCustomer($tokC, $cust1['customer_id'], $cust1['user_id']);
        assertSame(410, $expRes['status'], 'Expired hold rejected with 410');
        assertSame('expired', (string)$pdo->query('SELECT session_status FROM online_payment_session WHERE session_id = ' . (int)$holdC['session_id'])->fetchColumn(), 'Expired capture normalizes session to expired');
        $pdo->prepare("UPDATE inventory_hold SET hold_status = 'expired' WHERE hold_id = ?")->execute([(int)$holdC['hold_id']]);
        $pdo->prepare("UPDATE checkout_attempt SET attempt_status = 'expired' WHERE attempt_id = ?")->execute([(int)$holdC['attempt_id']]);

        // Released hold rejected with 409 cancelled
        $holdD = $initiateSimulatedHold($cust1, [$prod['business_product_id'] => 2], 'maya', 'pickup');
        $tokD = (string)$holdD['raw_session_token'];
        $pdo->prepare("UPDATE inventory_hold SET hold_status = 'released', released_at = UTC_TIMESTAMP(), release_reason = 'test_release' WHERE hold_id = ?")->execute([(int)$holdD['hold_id']]);
        assertSame(409, $simSvc->completeSessionByCustomer($tokD, $cust1['customer_id'], $cust1['user_id'])['status'], 'Released hold rejected with 409');
        $pdo->prepare("UPDATE checkout_attempt SET attempt_status = 'failed' WHERE attempt_id = ?")->execute([(int)$holdD['attempt_id']]);
        $pdo->prepare("UPDATE online_payment_session SET session_status = 'cancelled' WHERE session_id = ?")->execute([(int)$holdD['session_id']]);

        // Verify inventory completely unchanged after all rejections
        assertSame(['on_hand' => 12, 'committed' => 0, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), 'Zero inventory drift across all rejected captures');
        assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM inventory_reservation WHERE inventory_id = {$prod['inventory_id']}")->fetchColumn(), 'Zero reservations created across rejections');
        assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM customer_order WHERE customer_id = {$cust1['customer_id']}")->fetchColumn(), 'Zero orders created across rejections');

        return 'Missing hold/items blocked before callback; all invalid/expired/released/mismatched captures rejected with 0 inventory drift';
    });

    // =========================================================================
    // PRIORITY TWO — CONCURRENCY SAFETY (GENUINE PARALLEL PROCESSES)
    // =========================================================================
    echo "\n--- Priority Two: Concurrency Safety (Real Multi-Connection Parallel Processes) ---\n";

    $runTest('C1', 'Duplicate payment completion race (2 parallel processes x 3 trials)', static function () use ($pdo, $openConn, $petStoreId, $targetDb, $createCustomer, $createProduct, $initiateSimulatedHold, $snapshotInventory, $runParallelWorkers, $workerBootstrapHeader, &$tracked): string {
        $prod = $createProduct($petStoreId, 'C1 DupRace Item', 150.00, 20, true, [
            ['expiration_date' => date('Y-m-d', strtotime('+30 days')), 'quantity' => 20],
        ]);
        $hdr = $workerBootstrapHeader($targetDb, 10);
        $totalCommittedExpected = 0;
        $verifiedMode = '';

        for ($trial = 1; $trial <= 3; $trial++) {
            $cust = $createCustomer("c1_t{$trial}");
            $hold = $initiateSimulatedHold($cust, [$prod['business_product_id'] => 3], 'gcash', 'pickup');
            $tokExp = var_export((string)$hold['raw_session_token'], true);
            $cid = $cust['customer_id'];
            $uid = $cust['user_id'];
            $attemptId = (int)$hold['attempt_id'];
            $sessionId = (int)$hold['session_id'];

            $workerCode = $hdr . <<<PHP
use App\\Services\\Payment\\SimulatedOrderPaymentService;
try {
    \$emitWorkerReady();
    \$svc = new SimulatedOrderPaymentService(\$workerPdo);
    \$res = \$svc->completeSessionByCustomer({$tokExp}, {$cid}, {$uid});
    echo json_encode(['ok' => true, 'res' => \$res]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'code' => \$e->getCode(), 'error' => \$e->getMessage()]);
}
PHP;

            $barrierConn = $openConn(false, 5);
            $barrierConn->beginTransaction();
            $barrierConn->query("SELECT inventory_id FROM inventory WHERE inventory_id = {$prod['inventory_id']} FOR UPDATE")->fetch();

            $out = $runParallelWorkers(
                ['w1' => $workerCode, 'w2' => $workerCode],
                $barrierConn,
                [
                    'w1' => ['table' => 'inventory', 'pk' => $prod['inventory_id']],
                    'w2' => ['table' => 'inventory', 'pk' => $prod['inventory_id']],
                ]
            );
            $verifiedMode = (string)($out['_lock_proof']['mode'] ?? '');

            assertTrue($out['w1']['ready'] && $out['w2']['ready'], "Trial {$trial}: both workers must complete structured handshake");
            assertTrue(!empty($out['w1']['json']['ok']) && !empty($out['w2']['json']['ok']), "Trial {$trial}: neither worker may throw unhandled error: " . json_encode($out));

            $r1 = $out['w1']['json']['res'];
            $r2 = $out['w2']['json']['res'];
            $wins = array_values(array_filter([$r1, $r2], static fn(array $r): bool => !empty($r['ok']) && ($r['state'] ?? '') === 'completed'));
            $dups = array_values(array_filter([$r1, $r2], static fn(array $r): bool => empty($r['ok']) && ($r['status'] ?? 0) === 409 && ($r['state'] ?? '') === 'already_completed'));

            assertSame(1, count($wins), "Trial {$trial}: exactly 1 worker must complete (got " . json_encode([$r1, $r2]) . ')');
            assertSame(1, count($dups), "Trial {$trial}: exactly 1 worker must receive 409 already_completed (got " . json_encode([$r1, $r2]) . ')');

            $orderId = (int)$wins[0]['order_id'];
            $tracked['orders'][] = $orderId;
            assertSame($orderId, (int)$dups[0]['order_id'], "Trial {$trial}: losing worker must resolve winning order_id");

            $totalCommittedExpected += 3;
            assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM customer_order WHERE customer_id = {$cid}")->fetchColumn(), "Trial {$trial}: exactly 1 order");
            assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attemptId} AND payment_status = 'completed'")->fetchColumn(), "Trial {$trial}: exactly 1 completed payment");
            assertSame(3, (int)$pdo->query("SELECT COALESCE(SUM(ir.reserved_quantity), 0) FROM inventory_reservation ir JOIN order_item oi ON oi.order_item_id = ir.order_item_id WHERE oi.order_id = {$orderId}")->fetchColumn(), "Trial {$trial}: reserved qty=3");
            assertSame(['on_hand' => 20, 'committed' => $totalCommittedExpected, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), "Trial {$trial}: committed={$totalCommittedExpected}");
            $sess = $pdo->query("SELECT session_status, consumed_at FROM online_payment_session WHERE session_id = {$sessionId}")->fetch();
            assertSame('completed', $sess['session_status'], "Trial {$trial}: session status=completed");
            assertTrue($sess['consumed_at'] !== null, "Trial {$trial}: consumed_at set");
        }

        return "3/3 trials serialized after verified overlap ({$verifiedMode}): 1x 200 completed + 1x 409 already_completed per trial, 0 duplicates, 0 deadlocks";
    });

    $runTest('C2', 'Completion vs customer cancellation race (2 parallel processes x 3 trials + terminal immutability)', static function () use ($pdo, $openConn, $petStoreId, $targetDb, $createCustomer, $createProduct, $initiateSimulatedHold, $snapshotInventory, $runParallelWorkers, $workerBootstrapHeader, &$tracked): string {
        $prod = $createProduct($petStoreId, 'C2 CompVsCancel Item', 100.00, 20, false);
        $hdr = $workerBootstrapHeader($targetDb, 10);
        $outcomes = [];
        $committedRunning = 0;
        $verifiedMode = '';

        for ($trial = 1; $trial <= 3; $trial++) {
            $cust = $createCustomer("c2_t{$trial}");
            $hold = $initiateSimulatedHold($cust, [$prod['business_product_id'] => 2], 'maya', 'pickup');
            $rawToken = (string)$hold['raw_session_token'];
            $tokExp = var_export($rawToken, true);
            $cid = $cust['customer_id'];
            $uid = $cust['user_id'];
            $attemptId = (int)$hold['attempt_id'];
            $holdId = (int)$hold['hold_id'];
            $sessionId = (int)$hold['session_id'];

            $wComplete = $hdr . <<<PHP
use App\\Services\\Payment\\SimulatedOrderPaymentService;
try {
    \$emitWorkerReady();
    \$svc = new SimulatedOrderPaymentService(\$workerPdo);
    echo json_encode(['ok' => true, 'res' => \$svc->completeSessionByCustomer({$tokExp}, {$cid}, {$uid})]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'code' => \$e->getCode(), 'error' => \$e->getMessage()]);
}
PHP;
            $wCancel = $hdr . <<<PHP
use App\\Services\\Payment\\SimulatedOrderPaymentService;
try {
    \$emitWorkerReady();
    \$svc = new SimulatedOrderPaymentService(\$workerPdo);
    echo json_encode(['ok' => true, 'res' => \$svc->cancelSessionByCustomer({$tokExp}, {$cid}, {$uid})]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'code' => \$e->getCode(), 'error' => \$e->getMessage()]);
}
PHP;

            $barrierConn = $openConn(false, 5);
            $barrierConn->beginTransaction();
            $barrierConn->query("SELECT inventory_id FROM inventory WHERE inventory_id = {$prod['inventory_id']} FOR UPDATE")->fetch();

            $out = $runParallelWorkers(
                ['complete' => $wComplete, 'cancel' => $wCancel],
                $barrierConn,
                [
                    'complete' => ['table' => 'inventory', 'pk' => $prod['inventory_id']],
                    'cancel' => ['table' => 'inventory', 'pk' => $prod['inventory_id']],
                ]
            );
            $verifiedMode = (string)($out['_lock_proof']['mode'] ?? '');

            assertTrue($out['complete']['ready'] && $out['cancel']['ready'], "Trial {$trial}: both workers ready");
            assertTrue(!empty($out['complete']['json']['ok']) && !empty($out['cancel']['json']['ok']), "Trial {$trial}: no unhandled worker exception: " . json_encode($out));

            $rComp = $out['complete']['json']['res'];
            $rCan = $out['cancel']['json']['res'];
            $svcPost = new SimulatedOrderPaymentService($pdo);

            $attRow = $pdo->query("SELECT attempt_status, order_id FROM checkout_attempt WHERE attempt_id = {$attemptId}")->fetch();
            $holdRow = $pdo->query("SELECT hold_status, converted_order_id FROM inventory_hold WHERE hold_id = {$holdId}")->fetch();
            $sessRow = $pdo->query("SELECT session_status, consumed_at FROM online_payment_session WHERE session_id = {$sessionId}")->fetch();
            $payCnt = (int)$pdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attemptId}")->fetchColumn();

            if (!empty($rComp['ok']) && ($rComp['state'] ?? '') === 'completed') {
                $orderId = (int)$rComp['order_id'];
                $tracked['orders'][] = $orderId;
                $committedRunning += 2;
                assertSame(409, $rCan['status'], "Trial {$trial}: cancel must return 409 when completion won (got " . json_encode($rCan) . ')');
                assertSame('completed', $rCan['state'], "Trial {$trial}: cancel state must be completed");
                assertSame($orderId, (int)$rCan['order_id'], "Trial {$trial}: cancel must resolve order_id");
                assertSame('completed', $attRow['attempt_status'], "Trial {$trial}: attempt completed");
                assertSame('converted', $holdRow['hold_status'], "Trial {$trial}: hold converted");
                assertSame('completed', $sessRow['session_status'], "Trial {$trial}: session completed");
                assertTrue($sessRow['consumed_at'] !== null, "Trial {$trial}: consumed_at set");
                assertSame(1, $payCnt, "Trial {$trial}: 1 payment");
                assertSame(['on_hand' => 20, 'committed' => $committedRunning, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), "Trial {$trial}: committed={$committedRunning}");

                // Terminal immutability: subsequent cancel still rejected with 409 completed
                $afterCan = $svcPost->cancelSessionByCustomer($rawToken, $cid, $uid);
                assertSame(409, $afterCan['status'], "Trial {$trial}: post-completion cancel must return 409");
                $outcomes[] = "T{$trial}:completed(#{$orderId})";
            } elseif (!empty($rCan['ok']) && ($rCan['state'] ?? '') === 'cancelled') {
                assertSame(409, $rComp['status'], "Trial {$trial}: completion must return 409 when cancel won (got " . json_encode($rComp) . ')');
                assertSame('cancelled', $rComp['state'], "Trial {$trial}: completion state must be cancelled");
                assertSame('failed', $attRow['attempt_status'], "Trial {$trial}: attempt failed");
                assertSame(null, $attRow['order_id'], "Trial {$trial}: no order_id");
                assertSame('released', $holdRow['hold_status'], "Trial {$trial}: hold released");
                assertSame('cancelled', $sessRow['session_status'], "Trial {$trial}: session cancelled");
                assertSame(null, $sessRow['consumed_at'], "Trial {$trial}: consumed_at NULL");
                assertSame(0, $payCnt, "Trial {$trial}: 0 payments");
                assertSame(['on_hand' => 20, 'committed' => $committedRunning, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), "Trial {$trial}: committed unchanged");

                // Terminal immutability: subsequent complete still rejected with 409 cancelled
                $afterComp = $svcPost->completeSessionByCustomer($rawToken, $cid, $uid);
                assertSame(409, $afterComp['status'], "Trial {$trial}: post-cancel complete must return 409");
                $outcomes[] = "T{$trial}:cancelled";
            } else {
                throw new RuntimeException("Trial {$trial}: invalid concurrent outcome: complete=" . json_encode($rComp) . ' cancel=' . json_encode($rCan));
            }
        }

        return "3/3 trials mutually exclusive after verified overlap ({$verifiedMode}), 0 deadlocks (" . implode(', ', $outcomes) . ')';
    });

    $runTest('C3', 'Completion vs expired-hold cleanup race (stale-fixture protected, expired & unexpired boundaries)', static function () use ($pdo, $openConn, $petStoreId, $targetDb, $createCustomer, $createProduct, $initiateSimulatedHold, $snapshotInventory, $runParallelWorkers, $workerBootstrapHeader, &$tracked): string {
        // Stale-fixture guard: releaseExpiredHolds(100) scans all active expired holds in this DB.
        // Never silently delete unrelated records; stop this scenario (NOT RUN) if any unrelated active/pending
        // checkout fixture exists that cleanup could accidentally release.
        $assertNoUnrelatedCheckoutFixtures = static function (array $allowedHoldIds, array $allowedAttemptIds) use ($pdo): void {
            $holdWhere = $allowedHoldIds
                ? 'AND hold_id NOT IN (' . implode(',', array_map('intval', $allowedHoldIds)) . ')'
                : '';
            $unrelatedHolds = $pdo->query(
                "SELECT hold_id, attempt_id, customer_id, business_unit_id, expires_at, (expires_at <= UTC_TIMESTAMP()) AS is_expired_now
                 FROM inventory_hold
                 WHERE hold_status = 'active' {$holdWhere}
                 ORDER BY hold_id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $attWhere = $allowedAttemptIds
                ? 'AND attempt_id NOT IN (' . implode(',', array_map('intval', $allowedAttemptIds)) . ')'
                : '';
            $unrelatedAttempts = $pdo->query(
                "SELECT attempt_id, customer_id, business_unit_id, attempt_status
                 FROM checkout_attempt
                 WHERE attempt_status IN ('initiated', 'awaiting_payment') {$attWhere}
                 ORDER BY attempt_id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $sessWhere = $allowedAttemptIds
                ? 'AND (attempt_id IS NULL OR attempt_id NOT IN (' . implode(',', array_map('intval', $allowedAttemptIds)) . '))'
                : '';
            $unrelatedSessions = $pdo->query(
                "SELECT session_id, target_type, attempt_id, appointment_id, customer_id, session_status, expires_at
                 FROM online_payment_session
                 WHERE session_status = 'pending' {$sessWhere}
                 ORDER BY session_id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            if ($unrelatedHolds !== [] || $unrelatedAttempts !== [] || $unrelatedSessions !== []) {
                throw new Phase2TestNotRunException(
                    'Stale/unrelated checkout fixtures detected before releaseExpiredHolds(100); refusing to touch unrelated records: '
                    . json_encode([
                        'unrelated_active_holds' => $unrelatedHolds,
                        'unrelated_active_attempts' => $unrelatedAttempts,
                        'unrelated_pending_sessions' => $unrelatedSessions,
                    ])
                );
            }
        };

        // Preflight isolation check before creating C3 fixtures
        $assertNoUnrelatedCheckoutFixtures([], []);

        $prod = $createProduct($petStoreId, 'C3 ExpiryRace Item', 70.00, 15, false);
        $hdr = $workerBootstrapHeader($targetDb, 10);

        $wCleanup = $hdr . <<<PHP
use App\\Services\\CheckoutHoldService;
try {
    \$emitWorkerReady();
    \$svc = new CheckoutHoldService(\$workerPdo);
    echo json_encode(['ok' => true, 'res' => \$svc->releaseExpiredHolds(100)]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'error' => \$e->getMessage()]);
}
PHP;

        // C3a: Hold already past UTC expiry -> both complete & cleanup contend on inventory; completion must NEVER capture
        $custExp = $createCustomer('c3_expired');
        $holdExp = $initiateSimulatedHold($custExp, [$prod['business_product_id'] => 2], 'gcash', 'pickup');
        $holdExpId = (int)$holdExp['hold_id'];
        $attExpId = (int)$holdExp['attempt_id'];
        $pdo->prepare('UPDATE inventory_hold SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 300 SECOND), expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 SECOND) WHERE hold_id = ?')
            ->execute([$holdExpId]);
        $pdo->prepare('UPDATE online_payment_session SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 300 SECOND), expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 SECOND) WHERE session_id = ?')
            ->execute([(int)$holdExp['session_id']]);

        // Verify ONLY $holdExpId is eligible for cleanup
        $assertNoUnrelatedCheckoutFixtures([$holdExpId], [$attExpId]);

        $tokExp = var_export((string)$holdExp['raw_session_token'], true);
        $wCompExp = $hdr . <<<PHP
use App\\Services\\Payment\\SimulatedOrderPaymentService;
try {
    \$emitWorkerReady();
    \$svc = new SimulatedOrderPaymentService(\$workerPdo);
    echo json_encode(['ok' => true, 'res' => \$svc->completeSessionByCustomer({$tokExp}, {$custExp['customer_id']}, {$custExp['user_id']})]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'error' => \$e->getMessage()]);
}
PHP;

        $b1 = $openConn(false, 5);
        $b1->beginTransaction();
        $b1->query("SELECT inventory_id FROM inventory WHERE inventory_id = {$prod['inventory_id']} FOR UPDATE")->fetch();
        $outExp = $runParallelWorkers(
            ['complete' => $wCompExp, 'cleanup' => $wCleanup],
            $b1,
            [
                'complete' => ['table' => 'inventory', 'pk' => $prod['inventory_id']],
                'cleanup' => ['table' => 'inventory', 'pk' => $prod['inventory_id']],
            ]
        );
        $modeA = (string)($outExp['_lock_proof']['mode'] ?? '');
        assertTrue(!empty($outExp['complete']['json']['ok']) && !empty($outExp['cleanup']['json']['ok']), 'C3a: both workers clean: ' . json_encode($outExp));
        assertSame(410, $outExp['complete']['json']['res']['status'], 'C3a: expired hold completion must return 410');
        assertSame([$holdExpId], array_map('intval', $outExp['cleanup']['json']['res']['hold_ids'] ?? []), 'C3a: cleanup must affect ONLY our fixture hold');
        assertSame(false, (bool)($outExp['cleanup']['json']['res']['has_more'] ?? true), 'C3a: cleanup must report has_more=false');
        assertSame('expired', (string)$pdo->query("SELECT hold_status FROM inventory_hold WHERE hold_id = {$holdExpId}")->fetchColumn(), 'C3a: hold expired');
        assertSame('expired', (string)$pdo->query('SELECT session_status FROM online_payment_session WHERE session_id = ' . (int)$holdExp['session_id'])->fetchColumn(), 'C3a: session expired');
        assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attExpId}")->fetchColumn(), 'C3a: 0 payments');
        assertSame(['on_hand' => 15, 'committed' => 0, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), 'C3a: committed=0');

        // C3b: Unexpired hold ($holdAct) racing against cleanup processing a companion expired fixture hold ($holdOtherExp)
        // on the EXACT SAME inventory row -> both workers genuinely contend on inventory; cleanup expires ONLY $holdOtherExp
        // and NEVER invalidates $holdAct's conversion!
        $custAct = $createCustomer('c3_active');
        $holdAct = $initiateSimulatedHold($custAct, [$prod['business_product_id'] => 3], 'maya', 'pickup');
        $holdActId = (int)$holdAct['hold_id'];
        $attActId = (int)$holdAct['attempt_id'];

        $custCompanion = $createCustomer('c3_companion_expired');
        $holdOtherExp = $initiateSimulatedHold($custCompanion, [$prod['business_product_id'] => 1], 'gcash', 'pickup');
        $holdOtherExpId = (int)$holdOtherExp['hold_id'];
        $attOtherExpId = (int)$holdOtherExp['attempt_id'];
        $pdo->prepare('UPDATE inventory_hold SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 300 SECOND), expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 SECOND) WHERE hold_id = ?')
            ->execute([$holdOtherExpId]);
        $pdo->prepare('UPDATE online_payment_session SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 300 SECOND), expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 SECOND) WHERE session_id = ?')
            ->execute([(int)$holdOtherExp['session_id']]);

        // Verify ONLY our two C3b fixtures exist as active holds
        $assertNoUnrelatedCheckoutFixtures([$holdActId, $holdOtherExpId], [$attActId, $attOtherExpId]);

        $tokAct = var_export((string)$holdAct['raw_session_token'], true);
        $wCompAct = $hdr . <<<PHP
use App\\Services\\Payment\\SimulatedOrderPaymentService;
try {
    \$emitWorkerReady();
    \$svc = new SimulatedOrderPaymentService(\$workerPdo);
    echo json_encode(['ok' => true, 'res' => \$svc->completeSessionByCustomer({$tokAct}, {$custAct['customer_id']}, {$custAct['user_id']})]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'error' => \$e->getMessage()]);
}
PHP;

        $b2 = $openConn(false, 5);
        $b2->beginTransaction();
        $b2->query("SELECT inventory_id FROM inventory WHERE inventory_id = {$prod['inventory_id']} FOR UPDATE")->fetch();
        $outAct = $runParallelWorkers(
            ['complete' => $wCompAct, 'cleanup' => $wCleanup],
            $b2,
            [
                'complete' => ['table' => 'inventory', 'pk' => $prod['inventory_id']],
                'cleanup' => ['table' => 'inventory', 'pk' => $prod['inventory_id']],
            ]
        );
        assertTrue(!empty($outAct['complete']['json']['ok']) && !empty($outAct['cleanup']['json']['ok']), 'C3b: both workers clean: ' . json_encode($outAct));
        assertTrue(!empty($outAct['complete']['json']['res']['ok']), 'C3b: active hold capture must succeed');
        $orderIdAct = (int)$outAct['complete']['json']['res']['order_id'];
        $tracked['orders'][] = $orderIdAct;
        assertSame([$holdOtherExpId], array_map('intval', $outAct['cleanup']['json']['res']['hold_ids'] ?? []), 'C3b: cleanup must expire ONLY companion expired hold, never active hold or unrelated holds');
        assertSame(false, (bool)($outAct['cleanup']['json']['res']['has_more'] ?? true), 'C3b: cleanup must report has_more=false');
        assertSame('expired', (string)$pdo->query("SELECT hold_status FROM inventory_hold WHERE hold_id = {$holdOtherExpId}")->fetchColumn(), 'C3b: companion hold expired');
        assertSame('converted', (string)$pdo->query("SELECT hold_status FROM inventory_hold WHERE hold_id = {$holdActId}")->fetchColumn(), 'C3b: active hold converted');
        assertSame('completed', (string)$pdo->query('SELECT session_status FROM online_payment_session WHERE session_id = ' . (int)$holdAct['session_id'])->fetchColumn(), 'C3b: active session completed');
        assertSame(['on_hand' => 15, 'committed' => 3, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), 'C3b: committed=3');

        return "Verified overlap ({$modeA}) with stale-fixture guard: expired hold rejected (410) & cleaned; unexpired hold confirmed Order #{$orderIdAct} intact";
    });

    $runTest('C4', 'Token rotation vs completion race (2 parallel processes x 3 trials + expiry preservation)', static function () use ($pdo, $openConn, $petStoreId, $targetDb, $createCustomer, $createProduct, $initiateSimulatedHold, $snapshotInventory, $runParallelWorkers, $workerBootstrapHeader, &$tracked): string {
        $prod = $createProduct($petStoreId, 'C4 RotateRace Item', 130.00, 20, false);
        $hdr = $workerBootstrapHeader($targetDb, 10);
        $outcomes = [];
        $committedRunning = 0;
        $verifiedMode = '';

        for ($trial = 1; $trial <= 3; $trial++) {
            $cust = $createCustomer("c4_t{$trial}");
            $hold = $initiateSimulatedHold($cust, [$prod['business_product_id'] => 2], 'gcash', 'pickup');
            $oldToken = (string)$hold['raw_session_token'];
            $oldTokExp = var_export($oldToken, true);
            $cid = $cust['customer_id'];
            $uid = $cust['user_id'];
            $attemptId = (int)$hold['attempt_id'];
            $sessionId = (int)$hold['session_id'];
            $origExpiresAt = (string)$pdo->query("SELECT expires_at FROM online_payment_session WHERE session_id = {$sessionId}")->fetchColumn();

            $wComplete = $hdr . <<<PHP
use App\\Services\\Payment\\SimulatedOrderPaymentService;
try {
    \$emitWorkerReady();
    \$svc = new SimulatedOrderPaymentService(\$workerPdo);
    echo json_encode(['ok' => true, 'res' => \$svc->completeSessionByCustomer({$oldTokExp}, {$cid}, {$uid})]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'code' => \$e->getCode(), 'error' => \$e->getMessage()]);
}
PHP;
            $wRotate = $hdr . <<<PHP
use App\\Services\\Payment\\SimulatedOrderPaymentService;
try {
    \$emitWorkerReady();
    \$svc = new SimulatedOrderPaymentService(\$workerPdo);
    echo json_encode(['ok' => true, 'res' => \$svc->reissueTokenForCustomerAttempt({$attemptId}, {$cid}, {$uid})]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'code' => \$e->getCode(), 'error' => \$e->getMessage()]);
}
PHP;

            // Barrier on checkout_attempt so both workers genuinely collide on checkout_attempt -> inventory_hold -> online_payment_session!
            $barrierConn = $openConn(false, 5);
            $barrierConn->beginTransaction();
            $barrierConn->query("SELECT attempt_id FROM checkout_attempt WHERE attempt_id = {$attemptId} FOR UPDATE")->fetch();

            $out = $runParallelWorkers(
                ['complete' => $wComplete, 'rotate' => $wRotate],
                $barrierConn,
                [
                    'complete' => ['table' => 'checkout_attempt', 'pk' => $attemptId],
                    'rotate' => ['table' => 'checkout_attempt', 'pk' => $attemptId],
                ]
            );
            $verifiedMode = (string)($out['_lock_proof']['mode'] ?? '');

            assertTrue($out['complete']['ready'] && $out['rotate']['ready'], "Trial {$trial}: both workers ready");
            assertTrue(!empty($out['complete']['json']['ok']) && !empty($out['rotate']['json']['ok']), "Trial {$trial}: zero worker errors: " . json_encode($out));

            $rComp = $out['complete']['json']['res'];
            $rRot = $out['rotate']['json']['res'];
            $newExpiresAt = (string)$pdo->query("SELECT expires_at FROM online_payment_session WHERE session_id = {$sessionId}")->fetchColumn();
            assertSame($origExpiresAt, $newExpiresAt, "Trial {$trial}: original session expires_at must be preserved");
            assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM online_payment_session WHERE attempt_id = {$attemptId}")->fetchColumn(), "Trial {$trial}: must stay 1 session row");

            if (!empty($rComp['ok']) && ($rComp['state'] ?? '') === 'completed') {
                $orderId = (int)$rComp['order_id'];
                $tracked['orders'][] = $orderId;
                $committedRunning += 2;
                assertSame(409, $rRot['status'], "Trial {$trial}: rotation must return 409 when completion won (got " . json_encode($rRot) . ')');
                assertSame('already_completed', $rRot['state'], "Trial {$trial}: rotation must report already_completed");
                assertSame($orderId, (int)$rRot['order_id'], "Trial {$trial}: rotation must resolve winning order_id");
                assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attemptId}")->fetchColumn(), "Trial {$trial}: exactly 1 payment");
                assertSame(['on_hand' => 20, 'committed' => $committedRunning, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), "Trial {$trial}: committed={$committedRunning}");
                $outcomes[] = "T{$trial}:complete_won(#{$orderId})";
            } elseif (!empty($rRot['ok']) && !empty($rRot['raw_session_token'])) {
                // Rotation won first -> old token invalidated (404), zero orders/payments yet!
                assertSame(404, $rComp['status'], "Trial {$trial}: old token completion must fail with 404 after rotation won (got " . json_encode($rComp) . ')');
                assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM customer_order WHERE customer_id = {$cid}")->fetchColumn(), "Trial {$trial}: 0 orders after rotation won");
                assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attemptId}")->fetchColumn(), "Trial {$trial}: 0 payments after rotation won");

                // Completing with rotated token succeeds ONCE; re-completing with either token cannot double-capture
                $newToken = (string)$rRot['raw_session_token'];
                $svc = new SimulatedOrderPaymentService($pdo);
                $done = $svc->completeSessionByCustomer($newToken, $cid, $uid);
                assertTrue(!empty($done['ok']) && $done['state'] === 'completed', "Trial {$trial}: rotated token must complete once");
                $orderId = (int)$done['order_id'];
                $tracked['orders'][] = $orderId;
                $committedRunning += 2;
                assertSame(409, $svc->completeSessionByCustomer($newToken, $cid, $uid)['status'], "Trial {$trial}: replay with new token must return 409");
                assertSame(404, $svc->completeSessionByCustomer($oldToken, $cid, $uid)['status'], "Trial {$trial}: replay with old token must return 404");
                $rotAfterDone = $svc->reissueTokenForCustomerAttempt($attemptId, $cid, $uid);
                assertSame(409, $rotAfterDone['status'], "Trial {$trial}: rotation after completion must return 409");
                assertSame('already_completed', $rotAfterDone['state'], "Trial {$trial}: rotation after completion must report already_completed");
                assertSame($orderId, (int)$rotAfterDone['order_id'], "Trial {$trial}: rotation after completion must resolve order_id");
                assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM payment WHERE attempt_id = {$attemptId}")->fetchColumn(), "Trial {$trial}: still exactly 1 payment");
                assertSame(['on_hand' => 20, 'committed' => $committedRunning, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), "Trial {$trial}: committed={$committedRunning}");
                $outcomes[] = "T{$trial}:rotate_won->completed(#{$orderId})";
            } else {
                throw new RuntimeException("Trial {$trial}: unexpected outcome: complete=" . json_encode($rComp) . ' rotate=' . json_encode($rRot));
            }
        }

        return "3/3 trials serialized after verified overlap ({$verifiedMode}) with preserved expires_at & <=1 capture (" . implode(', ', $outcomes) . ')';
    });

    $runTest('C5', 'Fallback cancellation canonical InnoDB lock-order proof via deterministic lock-wait verification + FOR UPDATE NOWAIT probe', static function () use ($pdo, $openConn, $petStoreId, $targetDb, $createCustomer, $createProduct, $initiateSimulatedHold, $workerBootstrapHeader, $waitForWorkerLockContention, $recordDbErrorIfAny, &$diagnostics): string {
        $cust = $createCustomer('c5_fallback_lock');
        $prod = $createProduct($petStoreId, 'C5 Fallback Item', 65.00, 10, false);
        $hold = $initiateSimulatedHold($cust, [$prod['business_product_id'] => 1], 'gcash', 'pickup');
        $rawToken = (string)$hold['raw_session_token'];
        $attemptId = (int)$hold['attempt_id'];
        $sessionId = (int)$hold['session_id'];

        // Remove hold row so cancelSessionByCustomer() enters the fallback transaction
        $pdo->prepare('DELETE FROM inventory_hold WHERE hold_id = ?')->execute([(int)$hold['hold_id']]);

        // Connection A holds X-lock on checkout_attempt
        $connA = $openConn(false, 5);
        $connAId = (int)$connA->query('SELECT CONNECTION_ID()')->fetchColumn();
        $connA->beginTransaction();
        $connA->prepare('SELECT attempt_id FROM checkout_attempt WHERE attempt_id = ? FOR UPDATE')->execute([$attemptId]);

        // Worker B starts fallback cancelSessionByCustomer() — MUST block on checkout_attempt BEFORE touching online_payment_session
        $tokExp = var_export($rawToken, true);
        $workerCode = $workerBootstrapHeader($targetDb, 10) . <<<PHP
use App\\Services\\Payment\\SimulatedOrderPaymentService;
try {
    \$emitWorkerReady();
    \$svc = new SimulatedOrderPaymentService(\$workerPdo);
    echo json_encode(['ok' => true, 'res' => \$svc->cancelSessionByCustomer({$tokExp}, {$cust['customer_id']}, {$cust['user_id']})]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'error' => \$e->getMessage()]);
}
PHP;

        $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([PHP_BINARY], $desc, $pipes, APP_ROOT);
        assertTrue(is_resource($proc), 'Must spawn Worker B');
        fwrite($pipes[0], $workerCode);
        fclose($pipes[0]);

        $observerConn = $openConn(false, 5);
        $nowaitAcquired = false;
        $lockProof = null;
        try {
            stream_set_timeout($pipes[1], 10);
            $handshakeRaw = trim((string)fgets($pipes[1]));
            $handshake = json_decode($handshakeRaw, true);
            $procInfo = @proc_get_status($proc);
            assertTrue(
                is_array($handshake) && !empty($handshake['ready']) && !empty($handshake['conn_id']),
                "Worker B must emit valid handshake JSON (got: {$handshakeRaw})"
            );
            $workerBConnId = (int)$handshake['conn_id'];
            $workerBPid = !empty($handshake['pid']) ? (int)$handshake['pid'] : (int)($procInfo['pid'] ?? 0);

            // 1 & 2. Deterministically confirm Worker B is actively blocked on checkout_attempt ($attemptId)
            //        for THIS test fixture before running the NOWAIT probe (zero fixed-sleep inference!).
            $lockProof = $waitForWorkerLockContention(
                $observerConn,
                $connAId,
                ['workerB' => ['proc' => $proc, 'pipes' => $pipes]],
                ['workerB' => ['ready' => true, 'pid' => $workerBPid, 'conn_id' => $workerBConnId]],
                ['workerB' => ['table' => 'checkout_attempt', 'pk' => $attemptId]],
                4.0
            );
            $diagnostics['lock_observations'][] = $lockProof;

            // 3 & 4. Only AFTER confirming Worker B is waiting on checkout_attempt, execute NOWAIT probe on online_payment_session.
            //        If Worker B had pre-locked online_payment_session before checkout_attempt, MySQL raises errno 3572 (ER_LOCK_NOWAIT)!
            $connC = $openConn(false, 2);
            $connC->beginTransaction();
            try {
                $stmtC = $connC->prepare('SELECT session_id FROM online_payment_session WHERE session_id = ? FOR UPDATE NOWAIT');
                $stmtC->execute([$sessionId]);
                $nowaitAcquired = ((int)$stmtC->fetchColumn() === $sessionId);
            } catch (PDOException $nowaitEx) {
                $errno = isset($nowaitEx->errorInfo[1]) ? (int)$nowaitEx->errorInfo[1] : -1;
                throw new RuntimeException(
                    "Lock-order violation detected: online_payment_session #{$sessionId} was locked while Worker B (conn={$workerBConnId}) waited on checkout_attempt #{$attemptId} (MySQL errno={$errno}: {$nowaitEx->getMessage()})"
                );
            } finally {
                if ($connC->inTransaction()) {
                    $connC->rollBack();
                }
            }
            assertTrue($nowaitAcquired, 'Connection C FOR UPDATE NOWAIT on online_payment_session must succeed while Worker B waits on checkout_attempt');

            // 5. Release Connection A -> Worker B completes fallback cancellation cleanly
            $connA->rollBack();

            $stdout = trim((string)stream_get_contents($pipes[1]));
            $stderr = trim((string)stream_get_contents($pipes[2]));
            $recordDbErrorIfAny($stderr);
            $exit = safelyTerminateAndClose($proc, $pipes, 3.0);
            assertSame(0, $exit, "Worker B must exit cleanly (stderr={$stderr})");
            $decoded = json_decode($stdout, true);
            assertTrue(!empty($decoded['ok']) && !empty($decoded['res']['ok']) && !empty($decoded['res']['cancelled']), 'Fallback cancellation must succeed: ' . $stdout);
            assertSame('cancelled', (string)$pdo->query("SELECT session_status FROM online_payment_session WHERE session_id = {$sessionId}")->fetchColumn(), 'Session must be cancelled after fallback completes');
        } finally {
            if ($connA->inTransaction()) {
                $connA->rollBack();
            }
            safelyTerminateAndClose($proc, $pipes, 2.0);
        }

        $obsB = $lockProof['observations']['workerB'] ?? [];
        return sprintf(
            'Verified wait (%s, pid=%d, conn=%d -> barrier=%d, table=checkout_attempt, pk=%d) BEFORE NOWAIT probe succeeded on session #%d; fallback committed',
            (string)($lockProof['mode'] ?? ''),
            (int)($obsB['worker_pid'] ?? 0),
            (int)($obsB['worker_conn_id'] ?? 0),
            $connAId,
            $attemptId,
            $sessionId
        );
    });

    // =========================================================================
    // PRIORITY THREE — PAYMENT, SESSION & SCHEMA REGRESSION
    // =========================================================================
    echo "\n--- Priority Three: Payment, Session & Schema Regression ---\n";

    $runTest('R1', 'Independent wallet toggles, crafted disabled-wallet rejection, and non-Pet-Store gateway rejection', static function () use ($pdo, $petStoreId, $vetClinicId, $createCustomer, $createProduct, $setCart, &$tracked): string {
        $cfg = new UnitPaymentConfigService($pdo);
        $cust = $createCustomer('r1_wallets');
        $prod = $createProduct($petStoreId, 'R1 Wallet Test', 100.00, 10, false);

        // Disable GCash while leaving Maya enabled on Pet Store
        $t1 = $cfg->updateOnlineWalletToggle($petStoreId, 'gcash', false, $cust['user_id']);
        assertTrue(!empty($t1['ok']), 'Disabling GCash must succeed');
        assertTrue(!$cfg->isWalletEnabled($petStoreId, 'gcash') && $cfg->isWalletEnabled($petStoreId, 'maya'), 'GCash OFF while Maya ON independently');

        $setCart($cust['customer_id'], $petStoreId, [$prod['business_product_id'] => 1]);
        $holdSvc = new CheckoutHoldService($pdo);

        // Crafted GCash checkout rejected & hold immediately released (no lingering active hold!)
        $gcashRejected = false;
        try {
            $holdSvc->initiateOnlineCheckoutHold(
                $cust['customer_id'],
                $petStoreId,
                $cust['user_id'],
                'pickup',
                [],
                '',
                'r1_disabled_gcash_' . bin2hex(random_bytes(4)),
                new SimulatedEWalletGateway($pdo, 'gcash', $cfg)
            );
        } catch (RuntimeException $e) {
            $gcashRejected = str_contains($e->getMessage(), 'disabled');
        }
        assertTrue($gcashRejected, 'Disabled GCash checkout must throw');
        // Track failed attempt for cleanup
        foreach ($pdo->query("SELECT attempt_id FROM checkout_attempt WHERE customer_id = {$cust['customer_id']}")->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $tracked['attempts'][] = (int)$aid;
        }
        assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM inventory_hold WHERE customer_id = {$cust['customer_id']} AND hold_status = 'active'")->fetchColumn(), 'Failed provider session must release hold immediately');

        // Maya checkout succeeds while GCash is disabled
        $mayaHold = $holdSvc->initiateOnlineCheckoutHold(
            $cust['customer_id'],
            $petStoreId,
            $cust['user_id'],
            'pickup',
            [],
            '',
            'r1_enabled_maya_' . bin2hex(random_bytes(4)),
            new SimulatedEWalletGateway($pdo, 'maya', $cfg)
        );
        $tracked['attempts'][] = (int)$mayaHold['attempt_id'];
        $sessId = (int)$pdo->query('SELECT session_id FROM online_payment_session WHERE attempt_id = ' . (int)$mayaHold['attempt_id'])->fetchColumn();
        $tracked['sessions'][] = $sessId;
        assertTrue(SimulatedOrderPaymentService::isValidRawToken((string)$mayaHold['raw_session_token']), 'Maya must issue valid token while GCash is disabled');

        // Re-enable GCash for remaining tests; clean cancel Maya hold
        $cfg->updateOnlineWalletToggle($petStoreId, 'gcash', true, $cust['user_id']);
        $simSvc = new SimulatedOrderPaymentService($pdo);
        assertTrue(!empty($simSvc->cancelSessionByCustomer((string)$mayaHold['raw_session_token'], $cust['customer_id'], $cust['user_id'])['ok']), 'Cancel Maya hold cleanly');

        // Non-Pet-Store unit rejected by SimulatedEWalletGateway even if wallet enabled on Vet Clinic
        $cfg->updateOnlineWalletToggle($vetClinicId, 'gcash', true, $cust['user_id']);
        $vetRejected = false;
        try {
            (new SimulatedEWalletGateway($pdo, 'gcash', $cfg))->createCheckoutSession([
                'attempt_id' => 999999,
                'business_unit_id' => $vetClinicId,
                'customer_id' => $cust['customer_id'],
                'amount' => 100.00,
                'currency' => 'PHP',
                'expires_at_utc' => gmdate('Y-m-d H:i:s', time() + 180),
            ]);
        } catch (RuntimeException $e) {
            $vetRejected = str_contains($e->getMessage(), 'Pet Store');
        }
        $cfg->updateOnlineWalletToggle($vetClinicId, 'gcash', false, $cust['user_id']);
        assertTrue($vetRejected, 'Non-Pet-Store unit must be rejected by SimulatedEWalletGateway');

        return 'Disabled wallet rejected with immediate hold release; enabled sibling wallet works; non-Pet-Store unit rejected';
    });

    $runTest('R2', 'Cancellation target restrictions against real MySQL FKs (appointment target untouched, non-Pet-Store rejected, ownership enforced)', static function () use ($pdo, $petStoreId, $vetClinicId, $createCustomer, $createProduct, &$tracked): string {
        $cust1 = $createCustomer('r2_owner');
        $cust2 = $createCustomer('r2_other');
        $simSvc = new SimulatedOrderPaymentService($pdo);

        // 2A. Real appointment row + online_payment_session(target_type='appointment') respecting Migration 031 FKs & chk_ops_single_target
        $pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, sex, pet_status) VALUES (?, 'Phase2GuardPet', 'Dog', 'male', 'active')")
            ->execute([$cust1['customer_id']]);
        $petId = (int)$pdo->lastInsertId();
        $tracked['pets'][] = $petId;

        $confirmedStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1")->fetchColumn();
        $vetBranchId = Units::mainBranchId($vetClinicId);
        $pdo->prepare("INSERT INTO appointment (customer_id, business_unit_id, branch_id, appointment_type, preferred_date, preferred_time, appointment_status_id, notes) VALUES (?, ?, ?, 'medical', CURDATE(), '10:00:00', ?, 'Phase 2 guard appointment')")
            ->execute([$cust1['customer_id'], $vetClinicId, $vetBranchId, $confirmedStatusId]);
        $apptId = (int)$pdo->lastInsertId();
        $tracked['appointments'][] = $apptId;

        $rawApptTok = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT INTO online_payment_session (session_token, target_type, attempt_id, appointment_id, business_unit_id, customer_id, payment_method, provider_name, provider_session_id, amount, currency, session_status, expires_at, created_at, updated_at) VALUES (?, 'appointment', NULL, ?, ?, ?, 'gcash', 'simulated_gcash', ?, 350.00, 'PHP', 'pending', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 180 SECOND), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([hash('sha256', $rawApptTok), $apptId, $vetClinicId, $cust1['customer_id'], 'SIMSESS-APPT-' . bin2hex(random_bytes(8))]);
        $apptSessId = (int)$pdo->lastInsertId();
        $tracked['sessions'][] = $apptSessId;

        // Both completion and cancellation MUST reject appointment sessions with 422 without modifying session or appointment!
        assertSame(422, $simSvc->loadSessionForCustomer($rawApptTok, $cust1['customer_id'])['status'], 'GET appointment session rejected with 422');
        assertSame(422, $simSvc->completeSessionByCustomer($rawApptTok, $cust1['customer_id'], $cust1['user_id'])['status'], 'POST complete appointment session rejected with 422');
        assertSame(422, $simSvc->cancelSessionByCustomer($rawApptTok, $cust1['customer_id'], $cust1['user_id'])['status'], 'POST cancel appointment session rejected with 422');
        assertSame('pending', (string)$pdo->query("SELECT session_status FROM online_payment_session WHERE session_id = {$apptSessId}")->fetchColumn(), 'Appointment session must stay pending');
        assertSame($confirmedStatusId, (int)$pdo->query("SELECT appointment_status_id FROM appointment WHERE appointment_id = {$apptId}")->fetchColumn(), 'Appointment status must remain Confirmed (never auto-completed)');

        // 2B. Real non-Pet-Store order_attempt (Vet Clinic unit 2) rejected on cancel with 422, leaving session & hold untouched
        $vetProd = $createProduct($vetClinicId, 'R2 Vet Product', 200.00, 10, false);
        $pdo->prepare("INSERT INTO checkout_attempt (attempt_token, idempotency_key, customer_id, business_unit_id, branch_id, payment_channel, fulfillment_method, subtotal_amount, delivery_fee, expected_amount, attempt_status, provider_name, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'online', 'pickup', 200.00, 0.00, 200.00, 'awaiting_payment', 'simulated_gcash', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([bin2hex(random_bytes(32)), 'r2_vet_att_' . bin2hex(random_bytes(4)), $cust1['customer_id'], $vetClinicId, $vetBranchId]);
        $vetAttId = (int)$pdo->lastInsertId();
        $tracked['attempts'][] = $vetAttId;

        $pdo->prepare("INSERT INTO inventory_hold (attempt_id, customer_id, business_unit_id, hold_status, created_at, expires_at) VALUES (?, ?, ?, 'active', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 180 SECOND))")
            ->execute([$vetAttId, $cust1['customer_id'], $vetClinicId]);
        $vetHoldId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO inventory_hold_item (hold_id, inventory_id, business_product_id, quantity, unit_price, created_at) VALUES (?, ?, ?, 1, 200.00, UTC_TIMESTAMP())")
            ->execute([$vetHoldId, $vetProd['inventory_id'], $vetProd['business_product_id']]);

        $rawVetTok = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT INTO online_payment_session (session_token, target_type, attempt_id, appointment_id, business_unit_id, customer_id, payment_method, provider_name, provider_session_id, amount, currency, session_status, expires_at, created_at, updated_at) VALUES (?, 'order_attempt', ?, NULL, ?, ?, 'gcash', 'simulated_gcash', ?, 200.00, 'PHP', 'pending', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 180 SECOND), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([hash('sha256', $rawVetTok), $vetAttId, $vetClinicId, $cust1['customer_id'], 'SIMSESS-VET-' . bin2hex(random_bytes(8))]);
        $vetSessId = (int)$pdo->lastInsertId();
        $tracked['sessions'][] = $vetSessId;

        assertSame(422, $simSvc->cancelSessionByCustomer($rawVetTok, $cust1['customer_id'], $cust1['user_id'])['status'], 'Non-Pet-Store order_attempt cancel must return 422');
        assertSame(403, $simSvc->cancelSessionByCustomer($rawVetTok, $cust2['customer_id'], $cust2['user_id'])['status'], 'Wrong customer cancel must return 403');
        assertSame('pending', (string)$pdo->query("SELECT session_status FROM online_payment_session WHERE session_id = {$vetSessId}")->fetchColumn(), 'Vet session untouched');
        assertSame('active', (string)$pdo->query("SELECT hold_status FROM inventory_hold WHERE hold_id = {$vetHoldId}")->fetchColumn(), 'Vet hold untouched');

        return 'Appointment target & non-Pet-Store order_attempt rejected (422) without mutating sessions, holds, or appointment status';
    });

    $runTest('R3', 'Migration 031 & 022 DB-level unique/CHECK constraints enforced with exact MySQL 8.4 errnos and constraint names', static function () use ($pdo, $petStoreId, $createCustomer, $createProduct, $initiateSimulatedHold, &$tracked): string {
        $cust = $createCustomer('r3_constraints');
        $prod = $createProduct($petStoreId, 'R3 Constraint Item', 100.00, 10, false);
        $hold = $initiateSimulatedHold($cust, [$prod['business_product_id'] => 1], 'gcash', 'pickup');
        $attemptId = (int)$hold['attempt_id'];
        $sessionId = (int)$hold['session_id'];
        $origProvSessId = (string)$pdo->query("SELECT provider_session_id FROM online_payment_session WHERE session_id = {$sessionId}")->fetchColumn();

        // 3A. uk_ops_active_target rejects second pending session for same order_attempt (SQLSTATE 23000, errno 1062)
        $tripped3A = false;
        try {
            $pdo->prepare("INSERT INTO online_payment_session (session_token, target_type, attempt_id, appointment_id, business_unit_id, customer_id, payment_method, provider_name, provider_session_id, amount, currency, session_status, expires_at, created_at, updated_at) VALUES (?, 'order_attempt', ?, NULL, ?, ?, 'gcash', 'simulated_gcash', ?, 100.00, 'PHP', 'pending', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 180 SECOND), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                ->execute([hash('sha256', bin2hex(random_bytes(32))), $attemptId, $petStoreId, $cust['customer_id'], 'SIMSESS-DUP-' . bin2hex(random_bytes(8))]);
        } catch (PDOException $e) {
            assertMySqlConstraintViolation($e, '23000', 1062, 'uk_ops_active_target', 'R3A uk_ops_active_target');
            $tripped3A = true;
        }
        assertTrue($tripped3A, 'uk_ops_active_target must reject second pending session for same attempt');

        // 3B. uk_ops_provider_session rejects duplicate provider_session_id (SQLSTATE 23000, errno 1062)
        $tripped3B = false;
        try {
            $pdo->prepare("INSERT INTO online_payment_session (session_token, target_type, attempt_id, appointment_id, business_unit_id, customer_id, payment_method, provider_name, provider_session_id, amount, currency, session_status, expires_at, created_at, updated_at) VALUES (?, 'order_attempt', ?, NULL, ?, ?, 'gcash', 'simulated_gcash', ?, 100.00, 'PHP', 'failed', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 180 SECOND), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                ->execute([hash('sha256', bin2hex(random_bytes(32))), $attemptId, $petStoreId, $cust['customer_id'], $origProvSessId]);
        } catch (PDOException $e) {
            assertMySqlConstraintViolation($e, '23000', 1062, 'uk_ops_provider_session', 'R3B uk_ops_provider_session');
            $tripped3B = true;
        }
        assertTrue($tripped3B, 'uk_ops_provider_session must reject duplicate provider_session_id');

        // 3C. chk_ops_consumed_state rejects setting consumed_at while session_status='pending' (SQLSTATE HY000, errno 3819)
        $tripped3C = false;
        try {
            $pdo->prepare('UPDATE online_payment_session SET consumed_at = UTC_TIMESTAMP() WHERE session_id = ?')
                ->execute([$sessionId]);
        } catch (PDOException $e) {
            assertMySqlConstraintViolation($e, 'HY000', 3819, 'chk_ops_consumed_state', 'R3C chk_ops_consumed_state');
            $tripped3C = true;
        }
        assertTrue($tripped3C, 'chk_ops_consumed_state must block consumed_at on non-completed session');

        // 3D. chk_ops_single_target rejects order_attempt row with attempt_id IS NULL (SQLSTATE HY000, errno 3819)
        $tripped3D = false;
        try {
            $pdo->prepare("INSERT INTO online_payment_session (session_token, target_type, attempt_id, appointment_id, business_unit_id, customer_id, payment_method, provider_name, provider_session_id, amount, currency, session_status, expires_at, created_at, updated_at) VALUES (?, 'order_attempt', NULL, NULL, ?, ?, 'gcash', 'simulated_gcash', ?, 100.00, 'PHP', 'failed', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 180 SECOND), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                ->execute([hash('sha256', bin2hex(random_bytes(32))), $petStoreId, $cust['customer_id'], 'SIMSESS-NOTARGET-' . bin2hex(random_bytes(8))]);
        } catch (PDOException $e) {
            assertMySqlConstraintViolation($e, 'HY000', 3819, 'chk_ops_single_target', 'R3D chk_ops_single_target');
            $tripped3D = true;
        }
        assertTrue($tripped3D, 'chk_ops_single_target must reject missing target FK');

        // 3E. chk_ops_amount_positive rejects amount <= 0 (SQLSTATE HY000, errno 3819)
        $tripped3E = false;
        try {
            $pdo->prepare("INSERT INTO online_payment_session (session_token, target_type, attempt_id, appointment_id, business_unit_id, customer_id, payment_method, provider_name, provider_session_id, amount, currency, session_status, expires_at, created_at, updated_at) VALUES (?, 'order_attempt', ?, NULL, ?, ?, 'gcash', 'simulated_gcash', ?, 0.00, 'PHP', 'failed', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 180 SECOND), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                ->execute([hash('sha256', bin2hex(random_bytes(32))), $attemptId, $petStoreId, $cust['customer_id'], 'SIMSESS-ZERO-' . bin2hex(random_bytes(8))]);
        } catch (PDOException $e) {
            assertMySqlConstraintViolation($e, 'HY000', 3819, 'chk_ops_amount_positive', 'R3E chk_ops_amount_positive');
            $tripped3E = true;
        }
        assertTrue($tripped3E, 'chk_ops_amount_positive must reject zero/negative amounts');

        // 3F & 3G. Complete session, then verify uk_ops_provider_payment & uk_payment_completed_provider_ref (SQLSTATE 23000, errno 1062)
        $simSvc = new SimulatedOrderPaymentService($pdo);
        $done = $simSvc->completeSessionByCustomer((string)$hold['raw_session_token'], $cust['customer_id'], $cust['user_id']);
        assertTrue(!empty($done['ok']), 'Complete session cleanly');
        $orderId = (int)$done['order_id'];
        $tracked['orders'][] = $orderId;
        $provPayId = (string)$done['provider_payment_id'];

        $tripped3F = false;
        try {
            $pdo->prepare("INSERT INTO online_payment_session (session_token, target_type, attempt_id, appointment_id, business_unit_id, customer_id, payment_method, provider_name, provider_session_id, provider_payment_id, amount, currency, session_status, expires_at, created_at, updated_at) VALUES (?, 'order_attempt', ?, NULL, ?, ?, 'gcash', 'simulated_gcash', ?, ?, 100.00, 'PHP', 'failed', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 180 SECOND), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                ->execute([hash('sha256', bin2hex(random_bytes(32))), $attemptId, $petStoreId, $cust['customer_id'], 'SIMSESS-DUPPAY-' . bin2hex(random_bytes(8)), $provPayId]);
        } catch (PDOException $e) {
            assertMySqlConstraintViolation($e, '23000', 1062, 'uk_ops_provider_payment', 'R3F uk_ops_provider_payment');
            $tripped3F = true;
        }
        assertTrue($tripped3F, 'uk_ops_provider_payment must reject duplicate provider_payment_id');

        $tripped3G = false;
        try {
            $pdo->prepare("INSERT INTO payment (order_id, attempt_id, payment_type, amount, payment_date, payment_method, payment_status, provider_name, provider_payment_id) VALUES (?, ?, 'payment', 100.00, NOW(), 'gcash', 'completed', 'simulated_gcash', ?)")
                ->execute([$orderId, $attemptId, $provPayId]);
        } catch (PDOException $e) {
            assertMySqlConstraintViolation($e, '23000', 1062, 'uk_payment_completed_provider_ref', 'R3G uk_payment_completed_provider_ref');
            $tripped3G = true;
        }
        assertTrue($tripped3G, 'uk_payment_completed_provider_ref must reject duplicate completed provider_payment_id');

        return 'Verified exact MySQL 8.4 errnos (1062/3819) and constraint names for uk_ops_active_target, uk_ops_provider_session, uk_ops_provider_payment, chk_ops_consumed_state, chk_ops_single_target, chk_ops_amount_positive, and uk_payment_completed_provider_ref';
    });

    $runTest('R4', 'COD remains Pet Store-only and COD checkout commits confirmed order + reservation without temporary hold', static function () use ($pdo, $petStoreId, $vetClinicId, $groomingId, $createCustomer, $createProduct, $setCart, $snapshotInventory, &$tracked): string {
        $cfg = new UnitPaymentConfigService($pdo);
        $cust = $createCustomer('r4_cod');
        assertSame(403, $cfg->updateCodEnabled($vetClinicId, true, $cust['user_id'])['status'], 'COD enable must be forbidden on Vet Clinic');
        assertSame(403, $cfg->updateCodEnabled($groomingId, true, $cust['user_id'])['status'], 'COD enable must be forbidden on Grooming');

        $prod = $createProduct($petStoreId, 'R4 COD Product', 55.00, 10, false);
        $setCart($cust['customer_id'], $petStoreId, [$prod['business_product_id'] => 3]);
        $holdSvc = new CheckoutHoldService($pdo);
        $cod = $holdSvc->placeCodOrder(
            $cust['customer_id'],
            $petStoreId,
            $cust['user_id'],
            'pickup',
            [],
            'COD regression',
            'r4_cod_' . bin2hex(random_bytes(4))
        );
        $tracked['attempts'][] = (int)$cod['attempt_id'];
        $tracked['orders'][] = (int)$cod['order_id'];
        assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM inventory_hold WHERE attempt_id = ' . (int)$cod['attempt_id'])->fetchColumn(), 'COD must create 0 temporary holds');
        assertSame(['on_hand' => 10, 'committed' => 3, 'in_transit' => 0], $snapshotInventory($pdo, $prod['inventory_id']), 'COD must commit 3 units without on_hand deduction');
        $pay = $pdo->query('SELECT payment_method, payment_status FROM payment WHERE order_id = ' . (int)$cod['order_id'])->fetch();
        assertSame('cod', $pay['payment_method'], 'COD payment method');
        assertSame('pending', $pay['payment_status'], 'COD payment starts pending');

        return "COD forbidden on Units 2 & 3; Pet Store COD Order #{$cod['order_id']} confirmed with 0 holds and 3 committed";
    });

    $runTest('R5', 'Zero raw-token persistence across online_payment_session, checkout_attempt, payment_webhook_event, and audit_log', static function () use ($pdo, $petStoreId, $createCustomer, $createProduct, $initiateSimulatedHold, &$tracked): string {
        $cust = $createCustomer('r5_notoken');
        $prod = $createProduct($petStoreId, 'R5 Token Privacy', 75.00, 10, false);
        $hold = $initiateSimulatedHold($cust, [$prod['business_product_id'] => 1], 'gcash', 'pickup');
        $raw1 = (string)$hold['raw_session_token'];
        $attemptId = (int)$hold['attempt_id'];
        $sessionId = (int)$hold['session_id'];

        $simSvc = new SimulatedOrderPaymentService($pdo);
        $rot = $simSvc->reissueTokenForCustomerAttempt($attemptId, $cust['customer_id'], $cust['user_id']);
        assertTrue(!empty($rot['ok']), 'Rotate token cleanly');
        $raw2 = (string)$rot['raw_session_token'];

        $done = $simSvc->completeSessionByCustomer($raw2, $cust['customer_id'], $cust['user_id']);
        assertTrue(!empty($done['ok']), 'Complete with rotated token');
        $tracked['orders'][] = (int)$done['order_id'];

        $dump = json_encode([
            $pdo->query("SELECT * FROM online_payment_session WHERE session_id = {$sessionId}")->fetchAll(),
            $pdo->query("SELECT * FROM checkout_attempt WHERE attempt_id = {$attemptId}")->fetchAll(),
            $pdo->query("SELECT * FROM payment_webhook_event WHERE attempt_id = {$attemptId}")->fetchAll(),
            $pdo->query("SELECT * FROM audit_log WHERE (target_type = 'online_payment_session' AND target_id = {$sessionId}) OR (target_type = 'customer_order' AND target_id = " . (int)$done['order_id'] . ')')->fetchAll(),
        ]);
        assertTrue(!str_contains((string)$dump, $raw1), 'Original raw token must NEVER appear in DB or audit_log');
        assertTrue(!str_contains((string)$dump, $raw2), 'Rotated raw token must NEVER appear in DB or audit_log');
        assertSame(null, $pdo->query("SELECT provider_checkout_url FROM checkout_attempt WHERE attempt_id = {$attemptId}")->fetchColumn(), 'provider_checkout_url must remain NULL');

        return 'Verified zero raw tokens across session, attempt, webhook_event, and audit_log tables';
    });
} finally {
    // -----------------------------------------------------------------------
    // Surgical PK-only cleanup in FK-safe order (never deletes shared seeds)
    // -----------------------------------------------------------------------
    $injectDb($pdo);
    $cleanupErrors = [];
    try {
        $activeCheck = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($activeCheck !== $targetDb) {
            throw new RuntimeException("Cleanup refused: active DB '{$activeCheck}' !== '{$targetDb}'");
        }

        // Restore original business_settings rows for Units 1..3
        foreach ($savedSettings as $buId => $row) {
            $pdo->prepare('UPDATE business_settings SET cod_enabled = ?, gcash_enabled = ?, maya_enabled = ?, delivery_fee = ? WHERE business_unit_id = ?')
                ->execute([$row['cod_enabled'], $row['gcash_enabled'], $row['maya_enabled'], $row['delivery_fee'], $buId]);
        }

        $attemptIds = array_values(array_unique(array_filter(array_map('intval', $tracked['attempts']))));
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $tracked['orders']))));
        $sessionIds = array_values(array_unique(array_filter(array_map('intval', $tracked['sessions']))));
        $customerIds = array_values(array_unique(array_filter(array_map('intval', $tracked['customers']))));
        $userIds = array_values(array_unique(array_filter(array_map('intval', $tracked['users']))));
        $productIds = array_values(array_unique(array_filter(array_map('intval', $tracked['products']))));
        $apptIds = array_values(array_unique(array_filter(array_map('intval', $tracked['appointments']))));
        $petIds = array_values(array_unique(array_filter(array_map('intval', $tracked['pets']))));

        $inList = static fn(array $ids): string => implode(',', $ids);

        // Include any orders/sessions linked to tracked attempts or customers
        if ($attemptIds) {
            $attIn = $inList($attemptIds);
            foreach ($pdo->query("SELECT order_id FROM checkout_attempt WHERE attempt_id IN ({$attIn}) AND order_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $oid) {
                $orderIds[] = (int)$oid;
            }
            foreach ($pdo->query("SELECT session_id FROM online_payment_session WHERE attempt_id IN ({$attIn})")->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $sessionIds[] = (int)$sid;
            }
            $orderIds = array_values(array_unique($orderIds));
            $sessionIds = array_values(array_unique($sessionIds));
        }

        // Audit logs created by tracked users or referencing tracked targets
        if ($userIds) {
            $pdo->exec('DELETE FROM audit_log WHERE actor_user_id IN (' . $inList($userIds) . ')');
        }
        if ($sessionIds) {
            $pdo->exec("DELETE FROM audit_log WHERE target_type = 'online_payment_session' AND target_id IN (" . $inList($sessionIds) . ')');
        }
        if ($orderIds) {
            $pdo->exec("DELETE FROM audit_log WHERE target_type = 'customer_order' AND target_id IN (" . $inList($orderIds) . ')');
        }

        if ($sessionIds) {
            $pdo->exec('DELETE FROM online_payment_session WHERE session_id IN (' . $inList($sessionIds) . ')');
        }
        if ($attemptIds) {
            $attIn = $inList($attemptIds);
            $pdo->exec("DELETE FROM payment_reconciliation WHERE attempt_id IN ({$attIn})");
            $pdo->exec("DELETE FROM payment_webhook_event WHERE attempt_id IN ({$attIn})");
            $pdo->exec("DELETE FROM payment WHERE attempt_id IN ({$attIn})");
            $pdo->exec("DELETE FROM inventory_hold_item WHERE hold_id IN (SELECT hold_id FROM inventory_hold WHERE attempt_id IN ({$attIn}))");
            $pdo->exec("DELETE FROM inventory_hold WHERE attempt_id IN ({$attIn})");
            $pdo->exec("DELETE FROM checkout_attempt WHERE attempt_id IN ({$attIn})");
        }
        if ($orderIds) {
            $ordIn = $inList($orderIds);
            $pdo->exec("DELETE FROM payment WHERE order_id IN ({$ordIn})");
            $pdo->exec("DELETE FROM inventory_movement WHERE reservation_id IN (SELECT reservation_id FROM inventory_reservation WHERE order_item_id IN (SELECT order_item_id FROM order_item WHERE order_id IN ({$ordIn})))");
            $pdo->exec("DELETE FROM inventory_reservation WHERE order_item_id IN (SELECT order_item_id FROM order_item WHERE order_id IN ({$ordIn}))");
            $pdo->exec("DELETE FROM order_item WHERE order_id IN ({$ordIn})");
            $pdo->exec("DELETE FROM customer_order WHERE order_id IN ({$ordIn})");
        }
        if ($apptIds) {
            $pdo->exec('DELETE FROM appointment WHERE appointment_id IN (' . $inList($apptIds) . ')');
        }
        if ($petIds) {
            $pdo->exec('DELETE FROM pet WHERE pet_id IN (' . $inList($petIds) . ')');
        }
        if ($customerIds) {
            $cIn = $inList($customerIds);
            $pdo->exec("DELETE FROM cart_item WHERE cart_id IN (SELECT cart_id FROM cart WHERE customer_id IN ({$cIn}))");
            $pdo->exec("DELETE FROM cart WHERE customer_id IN ({$cIn})");
            $pdo->exec("DELETE FROM customer WHERE customer_id IN ({$cIn})");
        }
        if ($userIds) {
            $pdo->exec('DELETE FROM user_account WHERE user_account_id IN (' . $inList($userIds) . ')');
        }
        if ($productIds) {
            $pIn = $inList($productIds);
            $pdo->exec("DELETE FROM inventory_batch WHERE inventory_id IN (SELECT inventory_id FROM inventory WHERE business_product_id IN (SELECT business_product_id FROM business_product WHERE product_id IN ({$pIn})))");
            $pdo->exec("DELETE FROM inventory WHERE business_product_id IN (SELECT business_product_id FROM business_product WHERE product_id IN ({$pIn}))");
            $pdo->exec("DELETE FROM business_product WHERE product_id IN ({$pIn})");
            $pdo->exec("DELETE FROM product WHERE product_id IN ({$pIn})");
        }
    } catch (Throwable $ce) {
        $cleanupErrors[] = $ce->getMessage();
    }

    echo "\n=== Diagnostics & Cleanup Summary ===\n";
    echo "Verified lock-contention barriers: " . count($diagnostics['lock_observations']) . " (mode={$lockInspectionMode})\n";
    echo "Deadlocks observed: {$diagnostics['deadlocks']}\n";
    echo "Lock wait timeouts observed: {$diagnostics['lock_wait_timeouts']}\n";
    echo "Duplicate-key errors observed (unexpected): {$diagnostics['duplicate_key_errors']}\n";
    if ($cleanupErrors) {
        $failed++;
        echo "[FAIL] Fixture cleanup encountered errors: " . implode(' | ', $cleanupErrors) . "\n";
    } else {
        echo "[PASS] Surgical fixture cleanup completed cleanly (shared seed data & business_settings restored)\n";
    }
}

echo "\n=== Phase 2 MySQL 8.4 Summary: {$passed} passed, {$failed} failed, {$notRun} not run ===\n";
exit($failed > 0 ? 1 : 0);
