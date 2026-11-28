<?php
declare(strict_types=1);

/**
 * Standalone Proof-of-Concept: PHP 8.3 PDO::ATTR_STATEMENT_CLASS Interception on Real MySQL 8.4.
 *
 * Purpose:
 *   Validates — BEFORE running the full Stage 3 integration harness — that:
 *     1. A non-persistent PDO subclass using PDO::ATTR_STATEMENT_CLASS with a protected
 *        PDOStatement subclass constructor intercepts PDO::prepare() and PDOStatement::execute()
 *        while running real native MySQL 8.4 prepared statements (ATTR_EMULATE_PREPARES => false).
 *     2. An armed one-shot interceptor can run a pre-failure probe callback and trigger a genuine
 *        MySQL 8.4 STRICT_TRANS_TABLES server-side rejection (error 1406 / SQLSTATE 22001) on
 *        `INSERT INTO audit_log` inside an uncommitted transaction, followed by clean ROLLBACK
 *        leaving zero committed rows.
 *
 * SAFETY:
 *   - CLI execution only.
 *   - Strict explicit disposable database allowlist (`vetgrpet_test_stage3_mysql`).
 *   - Never reads DB_DATABASE from .env; rejects protected/arbitrary DB names before connecting.
 *   - Never modifies schema, triggers, migrations, or production code; leaves zero committed rows.
 *
 * Manual execution (ONLY after provisioning `vetgrpet_test_stage3_mysql` and authorization):
 *   php tests/pdo_statement_interception_poc_mysql.php --db=vetgrpet_test_stage3_mysql
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

$allowedDbs = ['vetgrpet_test_stage3_mysql'];

$targetDb = null;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--db=')) {
        $targetDb = trim(substr($arg, 5));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php tests/pdo_statement_interception_poc_mysql.php --db=vetgrpet_test_stage3_mysql\n";
        echo "Allowed disposable databases: " . implode(', ', $allowedDbs) . "\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n");
        exit(2);
    }
}

if ($targetDb === null || $targetDb === '') {
    $envDb = getenv('PAWCARINO_STAGE3_MYSQL_TEST_DB');
    $targetDb = is_string($envDb) ? trim($envDb) : '';
}

if ($targetDb === '' || !in_array($targetDb, $allowedDbs, true)) {
    fwrite(
        STDERR,
        "Refusing to run: target database '" . ($targetDb === '' ? '<empty>' : $targetDb) . "' is not in the strict allowlist.\n"
        . "Allowed disposable databases: " . implode(', ', $allowedDbs) . "\n"
        . "Supply via --db=vetgrpet_test_stage3_mysql or PAWCARINO_STAGE3_MYSQL_TEST_DB=vetgrpet_test_stage3_mysql.\n"
    );
    exit(2);
}

final class PocFaultInjectingPdo extends PDO
{
    public bool $faultArmed = false;
    public string $targetSqlSubstring = '';
    /** @var (callable(self, array<int, mixed>): void)|null */
    public $onBeforeFault = null;
    public bool $interceptorInvoked = false;
    /** @var array<int, mixed>|null */
    public ?array $lastFaultErrorInfo = null;

    public function __construct(string $dsn, string $user, string $pass, array $options = [])
    {
        parent::__construct($dsn, $user, $pass, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PocFaultInjectingStatement::class, [$this]]);
    }
}

final class PocFaultInjectingStatement extends PDOStatement
{
    private PocFaultInjectingPdo $owner;

    protected function __construct(PocFaultInjectingPdo $owner)
    {
        $this->owner = $owner;
    }

    public function execute(?array $params = null): bool
    {
        if (
            $this->owner->faultArmed
            && $this->owner->targetSqlSubstring !== ''
            && str_contains($this->queryString, $this->owner->targetSqlSubstring)
            && is_array($params)
        ) {
            $this->owner->faultArmed = false; // one-shot
            $this->owner->interceptorInvoked = true;
            if ($this->owner->onBeforeFault !== null) {
                ($this->owner->onBeforeFault)($this->owner, $params);
            }
            // Mutate action_code (index 2 in Audit::record() INSERT INTO audit_log) to 150 chars
            // so real MySQL 8.4 STRICT_TRANS_TABLES rejects with SQLSTATE 22001 / error 1406.
            $params[2] = str_repeat('X', 150);
            try {
                return parent::execute($params);
            } catch (PDOException $e) {
                $this->owner->lastFaultErrorInfo = $e->errorInfo;
                throw $e;
            }
        }

        return parent::execute($params);
    }
}

$envPath = dirname(__DIR__) . '/.env';
$env = is_file($envPath) ? parse_ini_file($envPath, false, INI_SCANNER_RAW) : [];
if ($env === false) {
    fwrite(STDERR, "Unable to parse .env for host/port/credentials.\n");
    exit(2);
}

$host = (string)(getenv('DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1'));
$port = (string)(getenv('DB_PORT') ?: ($env['DB_PORT'] ?? '3310'));
$user = (string)(getenv('DB_USERNAME') ?: ($env['DB_USERNAME'] ?? ''));
$pass = (string)(getenv('DB_PASSWORD') ?: ($env['DB_PASSWORD'] ?? ''));

$pdo = new PocFaultInjectingPdo(
    "mysql:host={$host};port={$port};dbname={$targetDb};charset=utf8mb4",
    $user,
    $pass,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);
$pdo->exec("SET time_zone = '+00:00'");
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 2');

$actualDb = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if ($actualDb !== $targetDb || !in_array($actualDb, $allowedDbs, true)) {
    fwrite(STDERR, "ABORT: connected to '{$actualDb}', expected allowlisted '{$targetDb}'.\n");
    exit(2);
}

$version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
$sqlMode = (string)$pdo->query('SELECT @@sql_mode')->fetchColumn();
echo "Connected to {$actualDb} on MySQL {$version} (sql_mode={$sqlMode})\n";

if (!str_starts_with($version, '8.4.')) {
    fwrite(STDERR, "Refusing to run: expected MySQL 8.4.x, found '{$version}'.\n");
    exit(3);
}
if (!str_contains($sqlMode, 'STRICT_TRANS_TABLES') && !str_contains($sqlMode, 'STRICT_ALL_TABLES')) {
    fwrite(STDERR, "Refusing to run: MySQL strict mode (STRICT_TRANS_TABLES or STRICT_ALL_TABLES) is required, got '{$sqlMode}'.\n");
    exit(3);
}

$passed = 0;
$failed = 0;
$check = static function (string $label, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
};

$check('Preflight: MySQL 8.4 and STRICT_TRANS_TABLES/STRICT_ALL_TABLES active', true);

// Check 1: PDO::prepare() returns custom PDOStatement subclass with native MySQL prepares
$selStmt = $pdo->prepare('SELECT ? AS probe_val');
$check('PDO::prepare() returns PocFaultInjectingStatement instance', $selStmt instanceof PocFaultInjectingStatement);
$selStmt->execute(['ok_probe']);
$probeVal = $selStmt->fetchColumn();
$selStmt->closeCursor();
$check('Unarmed native prepared statement executes normally against MySQL', $probeVal === 'ok_probe', "got=" . var_export($probeVal, true));

// Check 2: Armed one-shot fault injection triggers genuine MySQL 1406 (SQLSTATE 22001) on INSERT INTO audit_log
$maxLogBefore = (int)$pdo->query('SELECT COALESCE(MAX(log_id), 0) FROM audit_log')->fetchColumn();
$probeRan = false;
$caughtSqlState = '';
$caughtDriverCode = 0;

$pdo->beginTransaction();
try {
    $pdo->faultArmed = true;
    $pdo->targetSqlSubstring = 'INSERT INTO audit_log';
    $pdo->onBeforeFault = static function (PocFaultInjectingPdo $conn, array $params) use (&$probeRan): void {
        $probeRan = true;
        // Confirm nested buffered query on same connection works cleanly before failing execute()
        $s = $conn->prepare('SELECT 1');
        $s->execute();
        $s->fetchColumn();
        $s->closeCursor();
    };

    $ins = $pdo->prepare(
        'INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, affected_employee_id, summary, old_value, new_value, ip_address)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    try {
        $ins->execute([null, null, 'poc.valid_code', 'employee', 0, null, 'PoC rollback test', null, null, null]);
    } catch (PDOException $e) {
        $caughtSqlState = (string)($e->errorInfo[0] ?? $e->getCode());
        $caughtDriverCode = (int)($e->errorInfo[1] ?? 0);
    }
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$maxLogAfter = (int)$pdo->query('SELECT COALESCE(MAX(log_id), 0) FROM audit_log')->fetchColumn();

$check('Armed one-shot interceptor invoked on INSERT INTO audit_log', $pdo->interceptorInvoked === true && $pdo->faultArmed === false);
$check('Pre-failure probe callback executed cleanly on same PDO connection', $probeRan === true);
$check(
    'MySQL 8.4 rejected oversized action_code with genuine SQLSTATE 22001 / error 1406',
    $caughtSqlState === '22001' && $caughtDriverCode === 1406
        && is_array($pdo->lastFaultErrorInfo)
        && (string)($pdo->lastFaultErrorInfo[0] ?? '') === '22001'
        && (int)($pdo->lastFaultErrorInfo[1] ?? 0) === 1406,
    "sqlstate={$caughtSqlState}, driverCode={$caughtDriverCode}"
);
$check('No audit_log rows committed (MAX(log_id) unchanged)', $maxLogAfter === $maxLogBefore, "before={$maxLogBefore}, after={$maxLogAfter}");

echo "\nPoC Results: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
