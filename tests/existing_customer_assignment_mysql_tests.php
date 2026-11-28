<?php
declare(strict_types=1);

/**
 * Controlled MySQL 8.4 Integration Test Harness for Stage 3:
 * Direct Employee Assignment for Eligible Existing Customer Accounts.
 *
 * Covers:
 *   - Scenario 1: Direct assignment of an eligible existing customer (no invitation, no duplicate account/customer).
 *   - Scenario 2: Invitation conflicts (2A same-unit active pending blocks, 2B expired historical does not block,
 *                 2C cross-unit active pending blocks globally with issuing-unit resolution message).
 *   - Scenario 3: Existing account-role preservation (non-assignable role, other-unit role, existing target-unit role)
 *                 + forged non-assignable / cross-unit role rejection with zero DB mutations.
 *   - Scenario 4: Genuine MySQL 8.4 server-side failure (error 1406 / SQLSTATE 22001) after `employee` and
 *                 `account_role` inserts have executed inside the transaction, verifying real InnoDB rollback
 *                 and advisory-lock acquisition + release via two independent connections.
 *
 * SAFETY:
 *   - CLI execution only.
 *   - Strict explicit disposable database allowlist (`vetgrpet_test_stage3_mysql`).
 *   - Never reads DB_DATABASE from .env; refuses protected, system, empty, or arbitrary DB names before connecting.
 *   - Atomic fixture setup inside transactions; strict primary-key-only cleanup in FK-safe order.
 *   - Cleanup failures are reported as test-run failures and print all remaining tracked fixture PKs for investigation.
 *   - Excludes optional advisory-lock contention sleep tests.
 *   - Does not modify schema, triggers, migrations, .env, or unrelated records.
 *
 * Manual execution (ONLY after provisioning `vetgrpet_test_stage3_mysql`, validating the standalone PoC, and authorization):
 *   1. php tests/pdo_statement_interception_poc_mysql.php --db=vetgrpet_test_stage3_mysql
 *   2. php tests/existing_customer_assignment_mysql_tests.php --db=vetgrpet_test_stage3_mysql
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
        echo "Usage: php tests/existing_customer_assignment_mysql_tests.php --db=vetgrpet_test_stage3_mysql\n";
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

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

require_once dirname(__DIR__) . '/app/Core/EnvConfig.php';
require_once dirname(__DIR__) . '/app/Core/Core.php';
require_once dirname(__DIR__) . '/app/Models/Audit.php';
require_once dirname(__DIR__) . '/app/Models/Units.php';
require_once dirname(__DIR__) . '/app/Models/AdminAccountService.php';
require_once dirname(__DIR__) . '/app/Services/EmployeeInvitationService.php';
require_once dirname(__DIR__) . '/app/Services/ExistingCustomerEmployeeAssignmentService.php';

use App\Services\ExistingCustomerEmployeeAssignmentService;

/**
 * Real MySQL 8.4 PDO subclass using PHP 8.3 PDO::ATTR_STATEMENT_CLASS for test-only
 * one-shot fault injection without weakening or altering production code.
 */
final class Stage3FaultInjectingPdo extends PDO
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
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [Stage3FaultInjectingStatement::class, [$this]]);
    }

    public function resetFaultState(): void
    {
        $this->faultArmed = false;
        $this->targetSqlSubstring = '';
        $this->onBeforeFault = null;
        $this->interceptorInvoked = false;
        $this->lastFaultErrorInfo = null;
    }
}

final class Stage3FaultInjectingStatement extends PDOStatement
{
    private Stage3FaultInjectingPdo $owner;

    protected function __construct(Stage3FaultInjectingPdo $owner)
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
            // Trigger genuine MySQL 8.4 STRICT_TRANS_TABLES error 1406 (SQLSTATE 22001)
            // on audit_log.action_code (VARCHAR(100)) after employee + account_role inserts ran.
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

$pdoOptions = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

$configureAndVerifyConn = static function (PDO $pdo) use ($targetDb, $allowedDbs): void {
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 2');
    $actual = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($actual !== $targetDb || !in_array($actual, $allowedDbs, true)) {
        throw new RuntimeException("ABORT: connected to '{$actual}', expected allowlisted '{$targetDb}'.");
    }
};

$dsn = "mysql:host={$host};port={$port};dbname={$targetDb};charset=utf8mb4";
$connA = new Stage3FaultInjectingPdo($dsn, $user, $pass, $pdoOptions);
$configureAndVerifyConn($connA);

$connB = new PDO($dsn, $user, $pass, $pdoOptions);
$configureAndVerifyConn($connB);

$connAId = (int)$connA->query('SELECT CONNECTION_ID()')->fetchColumn();
$mysqlVersion = (string)$connA->query('SELECT VERSION()')->fetchColumn();
$sqlMode = (string)$connA->query('SELECT @@sql_mode')->fetchColumn();
$isolation = (string)$connA->query('SELECT @@transaction_isolation')->fetchColumn();
echo "Connected to {$targetDb} on MySQL {$mysqlVersion} (connA={$connAId}, isolation={$isolation}, lock_wait_timeout=2s)\n";

// ---------------------------------------------------------------------------
// Preflight Checks (Read-Only)
// ---------------------------------------------------------------------------
if (!str_starts_with($mysqlVersion, '8.4.')) {
    fwrite(STDERR, "Refusing to run: expected MySQL 8.4.x, found {$mysqlVersion}.\n");
    exit(3);
}
if (!str_contains($sqlMode, 'STRICT_TRANS_TABLES') && !str_contains($sqlMode, 'STRICT_ALL_TABLES')) {
    fwrite(STDERR, "Refusing to run: MySQL strict mode (STRICT_TRANS_TABLES/STRICT_ALL_TABLES) is required, got '{$sqlMode}'.\n");
    exit(3);
}

$requiredTables = [
    'business_unit',
    'business_position',
    'role',
    'user_account',
    'customer',
    'employee',
    'account_role',
    'employee_invitation',
    'employee_invitation_role',
    'audit_log',
];
$tblStmt = $connB->prepare(
    'SELECT TABLE_NAME, ENGINE
     FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME IN (' . implode(',', array_fill(0, count($requiredTables), '?')) . ')'
);
$tblStmt->execute($requiredTables);
$foundTables = [];
foreach ($tblStmt->fetchAll() as $tr) {
    $foundTables[(string)$tr['TABLE_NAME']] = strtoupper((string)$tr['ENGINE']);
}
foreach ($requiredTables as $rt) {
    if (!isset($foundTables[$rt]) || $foundTables[$rt] !== 'INNODB') {
        fwrite(STDERR, "Refusing to run: required InnoDB table '{$rt}' is missing or not InnoDB.\n");
        exit(3);
    }
}

$idxCheck = $connB->query(
    "SELECT COUNT(*)
     FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'employee_invitation'
       AND INDEX_NAME = 'uk_emp_inv_active_pending_email'"
)->fetchColumn();
if ((int)$idxCheck < 1) {
    fwrite(STDERR, "Refusing to run: Migration 030 index 'uk_emp_inv_active_pending_email' not found on employee_invitation.\n");
    exit(3);
}

// Check for leftover disposable test fixtures before seeding anything
$leftoverUsers = (int)$connB->query("SELECT COUNT(*) FROM user_account WHERE email LIKE 'st3.%@example.invalid'")->fetchColumn();
$leftoverInvs = (int)$connB->query("SELECT COUNT(*) FROM employee_invitation WHERE invited_email LIKE 'st3.%@example.invalid'")->fetchColumn();
$leftoverRoles = (int)$connB->query("SELECT COUNT(*) FROM role WHERE role_name LIKE 'TEST_STAGE3_%'")->fetchColumn();
if ($leftoverUsers > 0 || $leftoverInvs > 0 || $leftoverRoles > 0) {
    fwrite(
        STDERR,
        "Refusing to run: {$targetDb} contains leftover Stage 3 fixtures "
        . "(users={$leftoverUsers}, invitations={$leftoverInvs}, roles={$leftoverRoles}).\n"
        . "No records were modified.\n"
    );
    exit(3);
}

// Resolve required seeded reference rows (Pet Store, Veterinary Clinic, positions, roles)
$unitsByName = [];
foreach ($connB->query("SELECT business_unit_id, business_unit_name FROM business_unit WHERE business_unit_status = 'active'")->fetchAll() as $u) {
    $unitsByName[(string)$u['business_unit_name']] = (int)$u['business_unit_id'];
}
$petStoreId = $unitsByName['Pet Store'] ?? 0;
$vetClinicId = $unitsByName['Veterinary Clinic'] ?? 0;
if ($petStoreId <= 0 || $vetClinicId <= 0) {
    fwrite(STDERR, "Refusing to run: active 'Pet Store' and 'Veterinary Clinic' business units must exist.\n");
    exit(3);
}

$rolesByName = [];
foreach ($connB->query('SELECT role_id, role_name FROM role')->fetchAll() as $r) {
    $rolesByName[(string)$r['role_name']] = (int)$r['role_id'];
}
foreach (['SYSTEM_ADMINISTRATOR', 'DELIVERY_PERSONNEL', 'RECEPTIONIST', 'VETERINARIAN_WORKSPACE'] as $reqRole) {
    if (empty($rolesByName[$reqRole])) {
        fwrite(STDERR, "Refusing to run: required seeded role '{$reqRole}' is missing.\n");
        exit(3);
    }
}

$posStmt = $connB->prepare(
    "SELECT position_name FROM business_position WHERE business_unit_id = ? AND position_status = 'active'"
);
$posStmt->execute([$petStoreId]);
$petPositions = array_map('strval', $posStmt->fetchAll(PDO::FETCH_COLUMN));
foreach (['Delivery Personnel', 'Receptionist'] as $reqPos) {
    if (!in_array($reqPos, $petPositions, true)) {
        fwrite(STDERR, "Refusing to run: active position '{$reqPos}' is missing in Pet Store.\n");
        exit(3);
    }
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

$check('Preflight: MySQL 8.4, InnoDB schema, Migration 030 index, seeded units/roles/positions, and clean DB verified', true);

// Validate PHP 8.3 PDO::ATTR_STATEMENT_CLASS interception works before running scenarios
$interceptionReady = ($connA->prepare('SELECT 1') instanceof Stage3FaultInjectingStatement);
$check('Preflight: Stage3FaultInjectingPdo statement interception active on real MySQL 8.4 connection', $interceptionReady);

$svcA = new ExistingCustomerEmployeeAssignmentService($connA);

// ---------------------------------------------------------------------------
// Helpers: Snapshots, Advisory-Lock Probes, Atomic Setup, Strict PK Cleanup
// ---------------------------------------------------------------------------
$fetchRowByPk = static function (PDO $pdo, string $table, string $pkCol, int $pkVal): ?array {
    $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE {$pkCol} = ? LIMIT 1");
    $stmt->execute([$pkVal]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
};

$fetchAccountRoles = static function (PDO $pdo, int $uid): array {
    $stmt = $pdo->prepare(
        'SELECT account_role_id, user_account_id, role_id, business_unit_id, created_at
         FROM account_role
         WHERE user_account_id = ?
         ORDER BY account_role_id ASC'
    );
    $stmt->execute([$uid]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
};

$tableCount = static function (PDO $pdo, string $table): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
};

$assertLockFree = static function (PDO $probeConn, string $lockName, string $label) use ($check): void {
    $freeStmt = $probeConn->prepare('SELECT IS_FREE_LOCK(?)');
    $freeStmt->execute([$lockName]);
    $isFree = (int)$freeStmt->fetchColumn();

    $usedStmt = $probeConn->prepare('SELECT IS_USED_LOCK(?)');
    $usedStmt->execute([$lockName]);
    $usedBy = $usedStmt->fetchColumn();

    $getStmt = $probeConn->prepare('SELECT GET_LOCK(?, 0)');
    $getStmt->execute([$lockName]);
    $acquired = (int)$getStmt->fetchColumn();
    if ($acquired === 1) {
        $relStmt = $probeConn->prepare('SELECT RELEASE_LOCK(?)');
        $relStmt->execute([$lockName]);
    }

    $check(
        "{$label}: advisory lock released and re-acquirable on second connection",
        $isFree === 1 && $usedBy === null && $acquired === 1,
        "is_free={$isFree}, used_by=" . var_export($usedBy, true) . ", probe_get={$acquired}"
    );
};

/**
 * Atomically seed a disposable actor + target customer (+ optional extra roles & invitations).
 * Rolls back completely on any failure so no partial/untracked fixture can ever commit.
 *
 * @param array{
 *   extra_roles?: list<array{role_name?:string, role_id?:int, business_unit_id:int}>,
 *   invitations?: list<array{business_unit_id:int, status:string, expires_offset_sec:int, role_id:int}>
 * } $opts
 * @return array<string, mixed>
 */
$seedFixture = static function (PDO $pdo, string $scenarioTag, array $opts = []) use ($petStoreId, $rolesByName): array {
    $rand = bin2hex(random_bytes(4));
    $actorEmail = "st3.actor.{$scenarioTag}.{$rand}@example.invalid";
    $actorUser = "st3_act_{$scenarioTag}_{$rand}";
    $custEmail = "st3.cust.{$scenarioTag}.{$rand}@example.invalid";
    $custUser = "st3_cst_{$scenarioTag}_{$rand}";
    $nowTs = time();
    $nowUtc = gmdate('Y-m-d H:i:s', $nowTs);
    $verifiedAt = '2026-06-15 08:30:00';
    $passwordHash = password_hash('Stage3CustomerPass!' . $rand, PASSWORD_DEFAULT);

    $pdo->beginTransaction();
    try {
        // 1. Disposable Pet Store System Administrator actor
        $pdo->prepare(
            "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
             VALUES (?, ?, ?, 'active', 0, ?)"
        )->execute([$actorEmail, $actorUser, password_hash('ActorPass!' . $rand, PASSWORD_DEFAULT), $verifiedAt]);
        $actorUid = (int)$pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
             VALUES (?, ?, 'Stage3', 'SysAdmin', 'System Administrator', NULL, 'active')"
        )->execute([$actorUid, $petStoreId]);
        $actorEid = (int)$pdo->lastInsertId();

        $pdo->prepare('INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)')
            ->execute([$actorUid, $rolesByName['SYSTEM_ADMINISTRATOR'], $petStoreId]);
        $actorArId = (int)$pdo->lastInsertId();

        // 2. Disposable eligible existing customer
        $pdo->prepare(
            "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
             VALUES (?, ?, ?, 'active', 0, ?)"
        )->execute([$custEmail, $custUser, $passwordHash, $verifiedAt]);
        $custUid = (int)$pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO customer (user_account_id, first_name, last_name, phone, address_line1, customer_status)
             VALUES (?, ?, ?, ?, ?, 'active')"
        )->execute([$custUid, 'Maria' . ucfirst($scenarioTag), 'Santos', '0917-555-0142', '42 Acacia St']);
        $custCid = (int)$pdo->lastInsertId();

        // 3. Optional disposable roles & pre-existing account_role rows on target customer
        $extraRoleIds = [];
        $extraRoleMap = [];
        $seededCustomerArIds = [];
        foreach (($opts['extra_roles'] ?? []) as $erSpec) {
            if (isset($erSpec['role_id'])) {
                $rid = (int)$erSpec['role_id'];
            } else {
                $rName = (string)$erSpec['role_name'];
                $pdo->prepare('INSERT INTO role (role_name, description) VALUES (?, ?)')
                    ->execute([$rName, 'Disposable Stage 3 MySQL test role']);
                $rid = (int)$pdo->lastInsertId();
                $extraRoleIds[] = $rid;
                $extraRoleMap[$rName] = $rid;
            }
            $pdo->prepare('INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)')
                ->execute([$custUid, $rid, (int)$erSpec['business_unit_id']]);
            $seededCustomerArIds[] = (int)$pdo->lastInsertId();
        }

        // 4. Optional decoupled employee_invitation fixtures obeying Migrations 029 & 030 CHECKs
        $invIds = [];
        foreach (($opts['invitations'] ?? []) as $invSpec) {
            $status = (string)$invSpec['status'];
            $offset = (int)$invSpec['expires_offset_sec'];
            $createdAt = $offset > 0
                ? gmdate('Y-m-d H:i:s', $nowTs - 60)
                : gmdate('Y-m-d H:i:s', $nowTs + $offset - 3600);
            $expiresAt = gmdate('Y-m-d H:i:s', $nowTs + $offset);
            $tokenHash = hash('sha256', bin2hex(random_bytes(32)));

            $pdo->prepare(
                "INSERT INTO employee_invitation (
                    user_account_id, employee_id, business_unit_id, invited_email,
                    first_name, last_name, username, phone, position_id, position_name,
                    token_hash, status, expires_at, accepted_at, revoked_at, revoke_reason,
                    replaced_invitation_id, email_submission_status, email_submitted_at,
                    email_failed_at, email_error, created_by_user_id, is_legacy_quarantined,
                    created_at, updated_at
                 ) VALUES (
                    NULL, NULL, ?, ?,
                    'Maria', 'Santos', NULL, '0917-555-0142', NULL, 'Delivery Personnel',
                    ?, ?, ?, NULL, NULL, NULL,
                    NULL, 'pending', NULL,
                    NULL, NULL, ?, 0,
                    ?, ?
                 )"
            )->execute([
                (int)$invSpec['business_unit_id'],
                $custEmail,
                $tokenHash,
                $status,
                $expiresAt,
                $actorUid,
                $createdAt,
                $nowUtc,
            ]);
            $invId = (int)$pdo->lastInsertId();
            $invIds[] = $invId;

            $pdo->prepare('INSERT INTO employee_invitation_role (invitation_id, role_id) VALUES (?, ?)')
                ->execute([$invId, (int)$invSpec['role_id']]);
        }

        $maxAuditBefore = (int)$pdo->query('SELECT COALESCE(MAX(log_id), 0) FROM audit_log')->fetchColumn();

        $pdo->commit();

        return [
            'tag' => $scenarioTag . '.' . $rand,
            'actor_uid' => $actorUid,
            'actor_eid' => $actorEid,
            'actor_ar_id' => $actorArId,
            'actor_email' => $actorEmail,
            'cust_uid' => $custUid,
            'cust_cid' => $custCid,
            'cust_email' => $custEmail,
            'cust_password_hash' => $passwordHash,
            'seeded_customer_ar_ids' => $seededCustomerArIds,
            'extra_role_ids' => $extraRoleIds,
            'extra_role_map' => $extraRoleMap,
            'inv_ids' => $invIds,
            'max_audit_log_id_before' => $maxAuditBefore,
            'lock_name' => 'pc_em_' . md5(strtolower(trim($custEmail))),
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
};

/**
 * Strict primary-key-only cleanup in FK-safe order.
 * Any cleanup failure or residual fixture record is reported as a test failure and prints
 * every remaining tracked primary key for safe investigation.
 */
$cleanupFixture = static function (
    Stage3FaultInjectingPdo $connA,
    PDO $connB,
    ?array $fx,
    string $scenarioLabel
) use ($check): void {
    $connA->resetFaultState();
    if ($connA->inTransaction()) {
        $connA->rollBack();
    }
    if ($connB->inTransaction()) {
        $connB->rollBack();
    }
    if ($fx === null) {
        return;
    }

    // Release advisory lock on both connections if somehow still held
    foreach ([$connA, $connB] as $c) {
        try {
            $rel = $c->prepare('SELECT RELEASE_LOCK(?)');
            $rel->execute([(string)$fx['lock_name']]);
        } catch (Throwable $ignore) {
        }
    }

    $tracked = [
        'audit_log_ids' => [],
        'inv_ids' => array_values(array_unique(array_map('intval', $fx['inv_ids'] ?? []))),
        'account_role_ids' => array_values(array_unique(array_merge(
            [(int)$fx['actor_ar_id']],
            array_map('intval', $fx['seeded_customer_ar_ids'] ?? [])
        ))),
        'employee_ids' => [(int)$fx['actor_eid']],
        'customer_ids' => [(int)$fx['cust_cid']],
        'user_account_ids' => [(int)$fx['cust_uid'], (int)$fx['actor_uid']],
        'extra_role_ids' => array_values(array_unique(array_map('intval', $fx['extra_role_ids'] ?? []))),
    ];

    try {
        // Reconcile exact primary keys committed during scenario execution (strictly scoped to disposable fixture UIDs)
        $empStmt = $connB->prepare('SELECT employee_id FROM employee WHERE user_account_id = ?');
        $empStmt->execute([(int)$fx['cust_uid']]);
        foreach ($empStmt->fetchAll(PDO::FETCH_COLUMN) as $eid) {
            $tracked['employee_ids'][] = (int)$eid;
        }
        $tracked['employee_ids'] = array_values(array_unique($tracked['employee_ids']));

        $arStmt = $connB->prepare('SELECT account_role_id FROM account_role WHERE user_account_id IN (?, ?)');
        $arStmt->execute([(int)$fx['cust_uid'], (int)$fx['actor_uid']]);
        foreach ($arStmt->fetchAll(PDO::FETCH_COLUMN) as $arid) {
            $tracked['account_role_ids'][] = (int)$arid;
        }
        $tracked['account_role_ids'] = array_values(array_unique($tracked['account_role_ids']));

        $logStmt = $connB->prepare('SELECT log_id FROM audit_log WHERE log_id > ? AND actor_user_id = ?');
        $logStmt->execute([(int)$fx['max_audit_log_id_before'], (int)$fx['actor_uid']]);
        foreach ($logStmt->fetchAll(PDO::FETCH_COLUMN) as $lid) {
            $tracked['audit_log_ids'][] = (int)$lid;
        }
        $tracked['audit_log_ids'] = array_values(array_unique($tracked['audit_log_ids']));

        // Delete strictly by primary key inside a single transaction in FK-safe child-to-parent order
        $connA->beginTransaction();
        try {
            $delLog = $connA->prepare('DELETE FROM audit_log WHERE log_id = ?');
            foreach ($tracked['audit_log_ids'] as $lid) {
                $delLog->execute([$lid]);
            }

            $delInvRole = $connA->prepare('DELETE FROM employee_invitation_role WHERE invitation_id = ?');
            $delInv = $connA->prepare('DELETE FROM employee_invitation WHERE invitation_id = ?');
            foreach ($tracked['inv_ids'] as $invId) {
                $delInvRole->execute([$invId]);
                $delInv->execute([$invId]);
            }

            $delAr = $connA->prepare('DELETE FROM account_role WHERE account_role_id = ?');
            foreach ($tracked['account_role_ids'] as $arid) {
                $delAr->execute([$arid]);
            }

            $delEmp = $connA->prepare('DELETE FROM employee WHERE employee_id = ?');
            foreach ($tracked['employee_ids'] as $eid) {
                $delEmp->execute([$eid]);
            }

            $delCust = $connA->prepare('DELETE FROM customer WHERE customer_id = ?');
            foreach ($tracked['customer_ids'] as $cid) {
                $delCust->execute([$cid]);
            }

            $delUa = $connA->prepare('DELETE FROM user_account WHERE user_account_id = ?');
            foreach ($tracked['user_account_ids'] as $uid) {
                $delUa->execute([$uid]);
            }

            $delRole = $connA->prepare('DELETE FROM role WHERE role_id = ?');
            foreach ($tracked['extra_role_ids'] as $rid) {
                $delRole->execute([$rid]);
            }

            $connA->commit();
        } catch (Throwable $e) {
            if ($connA->inTransaction()) {
                $connA->rollBack();
            }
            throw $e;
        }

        // Verify zero residual fixture records remain
        $remStmt = $connB->prepare('SELECT user_account_id FROM user_account WHERE user_account_id IN (?, ?)');
        $remStmt->execute([(int)$fx['cust_uid'], (int)$fx['actor_uid']]);
        $remUids = array_map('intval', $remStmt->fetchAll(PDO::FETCH_COLUMN));

        $remInvIds = [];
        if ($tracked['inv_ids'] !== []) {
            $q = $connB->prepare('SELECT invitation_id FROM employee_invitation WHERE invitation_id IN (' . implode(',', array_fill(0, count($tracked['inv_ids']), '?')) . ')');
            $q->execute($tracked['inv_ids']);
            $remInvIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        }

        $remRoleIds = [];
        if ($tracked['extra_role_ids'] !== []) {
            $q = $connB->prepare('SELECT role_id FROM role WHERE role_id IN (' . implode(',', array_fill(0, count($tracked['extra_role_ids']), '?')) . ')');
            $q->execute($tracked['extra_role_ids']);
            $remRoleIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        }

        if ($remUids !== [] || $remInvIds !== [] || $remRoleIds !== []) {
            $remaining = [
                'remaining_user_account_ids' => $remUids,
                'remaining_invitation_ids' => $remInvIds,
                'remaining_role_ids' => $remRoleIds,
                'tracked_pks' => $tracked,
            ];
            fwrite(STDERR, "[CLEANUP RESIDUAL] {$scenarioLabel}: " . json_encode($remaining, JSON_PRETTY_PRINT) . "\n");
            $check("{$scenarioLabel}: Strict PK-only cleanup removed all fixture rows", false, 'residual rows remain; see STDERR');
        } else {
            $check("{$scenarioLabel}: Strict PK-only cleanup verified clean", true);
        }
    } catch (Throwable $e) {
        fwrite(
            STDERR,
            "[CLEANUP FAILURE] {$scenarioLabel}: {$e->getMessage()}\n"
            . "Remaining tracked fixture PKs for manual investigation:\n"
            . json_encode($tracked, JSON_PRETTY_PRINT) . "\n"
        );
        $check("{$scenarioLabel}: Cleanup completed cleanly", false, $e->getMessage());
    }
};

// ===========================================================================
// Scenario 1 — Direct Assignment (Eligible Existing Customer)
// ===========================================================================
echo "\n--- Scenario 1: Direct assignment of eligible existing customer ---\n";
$fx1 = null;
try {
    $fx1 = $seedFixture($connA, 's1');

    $uaBefore = $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx1['cust_uid']);
    $custBefore = $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx1['cust_cid']);
    $uaCountBefore = $tableCount($connB, 'user_account');
    $custCountBefore = $tableCount($connB, 'customer');
    $invCountBefore = $tableCount($connB, 'employee_invitation');

    $lookup = $svcA->searchEligibleCustomers((int)$fx1['actor_uid'], $petStoreId, (string)$fx1['cust_email']);
    $check(
        'Scenario 1: Lookup finds eligible customer with strictly minimal fields',
        $lookup['ok'] === true
            && $lookup['status'] === 200
            && count($lookup['customers']) === 1
            && (int)$lookup['customers'][0]['user_account_id'] === (int)$fx1['cust_uid']
            && array_keys($lookup['customers'][0]) === ['user_account_id', 'customer_id', 'full_name', 'email']
    );

    $res = $svcA->assignExistingCustomerToUnit((int)$fx1['actor_uid'], $petStoreId, [
        'user_account_id' => (int)$fx1['cust_uid'],
        'business_unit_id' => $petStoreId,
        'position' => 'Delivery Personnel',
        'roles' => ['DELIVERY_PERSONNEL'],
    ]);
    $check('Scenario 1: Direct assignment succeeds with HTTP 201', $res['ok'] === true && $res['status'] === 201, json_encode($res));

    $eid = (int)($res['employee_id'] ?? 0);
    $empAfter = $eid > 0 ? $fetchRowByPk($connB, 'employee', 'employee_id', $eid) : null;
    $check(
        'Scenario 1: Employee row created with customer identity and assigned unit/position',
        $empAfter !== null
            && (int)$empAfter['user_account_id'] === (int)$fx1['cust_uid']
            && (int)$empAfter['business_unit_id'] === $petStoreId
            && (string)$empAfter['first_name'] === (string)$custBefore['first_name']
            && (string)$empAfter['last_name'] === (string)$custBefore['last_name']
            && (string)$empAfter['phone'] === (string)$custBefore['phone']
            && (string)$empAfter['position'] === 'Delivery Personnel'
            && (string)$empAfter['employee_status'] === 'active'
    );

    $uaAfter = $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx1['cust_uid']);
    $custAfter = $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx1['cust_cid']);
    $check('Scenario 1: user_account row preserved byte-for-byte with zero duplicate accounts', $uaAfter === $uaBefore && $tableCount($connB, 'user_account') === $uaCountBefore);
    $check('Scenario 1: customer row preserved byte-for-byte with zero duplicate customers', $custAfter === $custBefore && $tableCount($connB, 'customer') === $custCountBefore);
    $check('Scenario 1: Zero employee_invitation records created', $tableCount($connB, 'employee_invitation') === $invCountBefore);

    $rolesAfter = $fetchAccountRoles($connB, (int)$fx1['cust_uid']);
    $check(
        'Scenario 1: Exactly one DELIVERY_PERSONNEL account_role created for Unit 1',
        count($rolesAfter) === 1
            && (int)$rolesAfter[0]['role_id'] === $rolesByName['DELIVERY_PERSONNEL']
            && (int)$rolesAfter[0]['business_unit_id'] === $petStoreId
    );

    $logStmt = $connB->prepare('SELECT * FROM audit_log WHERE log_id > ? AND actor_user_id = ?');
    $logStmt->execute([(int)$fx1['max_audit_log_id_before'], (int)$fx1['actor_uid']]);
    $logs = $logStmt->fetchAll();
    $check(
        'Scenario 1: Audit event recorded with actor, unit, employee, position, roles, and zero secret leakage',
        count($logs) === 1
            && (string)$logs[0]['action_code'] === 'employee.assigned_existing_customer'
            && (int)$logs[0]['business_unit_id'] === $petStoreId
            && (int)$logs[0]['affected_employee_id'] === $eid
            && str_contains((string)$logs[0]['summary'], (string)$fx1['cust_email'])
            && !str_contains((string)$logs[0]['summary'], '$2y$')
    );

    $assertLockFree($connB, (string)$fx1['lock_name'], 'Scenario 1');

    $lookupAfter = $svcA->searchEligibleCustomers((int)$fx1['actor_uid'], $petStoreId, (string)$fx1['cust_email']);
    $check('Scenario 1: Assigned customer no longer appears in eligible lookup', $lookupAfter['ok'] === true && $lookupAfter['customers'] === []);

    $dupRes = $svcA->assignExistingCustomerToUnit((int)$fx1['actor_uid'], $petStoreId, [
        'user_account_id' => (int)$fx1['cust_uid'],
        'business_unit_id' => $petStoreId,
        'position' => 'Receptionist',
        'roles' => ['RECEPTIONIST'],
    ]);
    $check('Scenario 1: Duplicate assignment attempt fails closed with HTTP 409', $dupRes['ok'] === false && $dupRes['status'] === 409);
} catch (Throwable $e) {
    $check('Scenario 1: Unexpected exception', false, $e->getMessage());
} finally {
    $cleanupFixture($connA, $connB, $fx1, 'Scenario 1');
}

// ===========================================================================
// Scenario 2A — Same-Unit Active Pending Invitation Conflict
// ===========================================================================
echo "\n--- Scenario 2A: Same-unit active pending invitation conflict ---\n";
$fx2a = null;
try {
    $fx2a = $seedFixture($connA, 's2a', [
        'invitations' => [[
            'business_unit_id' => $petStoreId,
            'status' => 'pending',
            'expires_offset_sec' => 172800,
            'role_id' => $rolesByName['DELIVERY_PERSONNEL'],
        ]],
    ]);

    $invBefore = $fetchRowByPk($connB, 'employee_invitation', 'invitation_id', (int)$fx2a['inv_ids'][0]);
    $uaBefore = $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx2a['cust_uid']);
    $custBefore = $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx2a['cust_cid']);

    $lookup = $svcA->searchEligibleCustomers((int)$fx2a['actor_uid'], $petStoreId, (string)$fx2a['cust_email']);
    $check('Scenario 2A: Same-unit active pending invite hides customer from lookup', $lookup['ok'] === true && $lookup['customers'] === []);

    $res = $svcA->assignExistingCustomerToUnit((int)$fx2a['actor_uid'], $petStoreId, [
        'user_account_id' => (int)$fx2a['cust_uid'],
        'business_unit_id' => $petStoreId,
        'position' => 'Delivery Personnel',
        'roles' => ['DELIVERY_PERSONNEL'],
    ]);
    $check(
        'Scenario 2A: Same-unit active pending invite blocks direct assignment with HTTP 409',
        $res['ok'] === false
            && $res['status'] === 409
            && str_contains((string)($res['errors']['user_account_id'] ?? ''), 'in this business unit'),
        json_encode($res)
    );

    $empCnt = (int)$connB->query("SELECT COUNT(*) FROM employee WHERE user_account_id = " . (int)$fx2a['cust_uid'])->fetchColumn();
    $arCnt = count($fetchAccountRoles($connB, (int)$fx2a['cust_uid']));
    $logCnt = (int)$connB->query("SELECT COUNT(*) FROM audit_log WHERE log_id > " . (int)$fx2a['max_audit_log_id_before'] . " AND actor_user_id = " . (int)$fx2a['actor_uid'])->fetchColumn();
    $check('Scenario 2A: Zero employee, account_role, or audit_log rows created', $empCnt === 0 && $arCnt === 0 && $logCnt === 0);
    $check(
        'Scenario 2A: Pending invitation, user_account, and customer remain byte-for-byte unchanged',
        $fetchRowByPk($connB, 'employee_invitation', 'invitation_id', (int)$fx2a['inv_ids'][0]) === $invBefore
            && $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx2a['cust_uid']) === $uaBefore
            && $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx2a['cust_cid']) === $custBefore
    );

    $assertLockFree($connB, (string)$fx2a['lock_name'], 'Scenario 2A');
} catch (Throwable $e) {
    $check('Scenario 2A: Unexpected exception', false, $e->getMessage());
} finally {
    $cleanupFixture($connA, $connB, $fx2a, 'Scenario 2A');
}

// ===========================================================================
// Scenario 2B — Expired Historical Invitation Does Not Block Direct Assignment
// ===========================================================================
echo "\n--- Scenario 2B: Expired historical invitation does not block ---\n";
$fx2b = null;
try {
    $fx2b = $seedFixture($connA, 's2b', [
        'invitations' => [[
            'business_unit_id' => $petStoreId,
            'status' => 'expired',
            'expires_offset_sec' => -7200,
            'role_id' => $rolesByName['DELIVERY_PERSONNEL'],
        ]],
    ]);

    $invBefore = $fetchRowByPk($connB, 'employee_invitation', 'invitation_id', (int)$fx2b['inv_ids'][0]);

    $lookup = $svcA->searchEligibleCustomers((int)$fx2b['actor_uid'], $petStoreId, (string)$fx2b['cust_email']);
    $check('Scenario 2B: Customer with expired historical invitation remains eligible in lookup', $lookup['ok'] === true && count($lookup['customers']) === 1);

    $res = $svcA->assignExistingCustomerToUnit((int)$fx2b['actor_uid'], $petStoreId, [
        'user_account_id' => (int)$fx2b['cust_uid'],
        'business_unit_id' => $petStoreId,
        'position' => 'Delivery Personnel',
        'roles' => ['DELIVERY_PERSONNEL'],
    ]);
    $check('Scenario 2B: Direct assignment succeeds (HTTP 201) despite expired historical invitation', $res['ok'] === true && $res['status'] === 201, json_encode($res));
    $check(
        'Scenario 2B: Historical expired invitation row remains completely intact',
        $fetchRowByPk($connB, 'employee_invitation', 'invitation_id', (int)$fx2b['inv_ids'][0]) === $invBefore
    );

    $assertLockFree($connB, (string)$fx2b['lock_name'], 'Scenario 2B');
} catch (Throwable $e) {
    $check('Scenario 2B: Unexpected exception', false, $e->getMessage());
} finally {
    $cleanupFixture($connA, $connB, $fx2b, 'Scenario 2B');
}

// ===========================================================================
// Scenario 2C — Cross-Unit Active Pending Invitation Globally Blocks Assignment
// ===========================================================================
echo "\n--- Scenario 2C: Cross-unit active pending invitation globally blocks ---\n";
$fx2c = null;
try {
    $fx2c = $seedFixture($connA, 's2c', [
        'invitations' => [[
            'business_unit_id' => $vetClinicId, // Unit 2 (Veterinary Clinic)
            'status' => 'pending',
            'expires_offset_sec' => 172800,
            'role_id' => $rolesByName['VETERINARIAN_WORKSPACE'],
        ]],
    ]);

    $invBefore = $fetchRowByPk($connB, 'employee_invitation', 'invitation_id', (int)$fx2c['inv_ids'][0]);
    $uaBefore = $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx2c['cust_uid']);
    $custBefore = $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx2c['cust_cid']);

    $lookup = $svcA->searchEligibleCustomers((int)$fx2c['actor_uid'], $petStoreId, (string)$fx2c['cust_email']);
    $check('Scenario 2C: Cross-unit active pending invitation hides customer from Unit 1 lookup', $lookup['ok'] === true && $lookup['customers'] === []);

    $res = $svcA->assignExistingCustomerToUnit((int)$fx2c['actor_uid'], $petStoreId, [
        'user_account_id' => (int)$fx2c['cust_uid'],
        'business_unit_id' => $petStoreId,
        'position' => 'Delivery Personnel',
        'roles' => ['DELIVERY_PERSONNEL'],
    ]);
    $errText = (string)($res['errors']['user_account_id'] ?? '');
    $check(
        'Scenario 2C: Cross-unit active pending invite blocks Unit 1 assignment with HTTP 409 and issuing-unit guidance',
        $res['ok'] === false
            && $res['status'] === 409
            && str_contains($errText, 'another business unit')
            && str_contains($errText, 'issuing business unit'),
        json_encode($res)
    );

    $empCnt = (int)$connB->query("SELECT COUNT(*) FROM employee WHERE user_account_id = " . (int)$fx2c['cust_uid'])->fetchColumn();
    $arCnt = count($fetchAccountRoles($connB, (int)$fx2c['cust_uid']));
    $logCnt = (int)$connB->query("SELECT COUNT(*) FROM audit_log WHERE log_id > " . (int)$fx2c['max_audit_log_id_before'] . " AND actor_user_id = " . (int)$fx2c['actor_uid'])->fetchColumn();
    $check('Scenario 2C: Zero employee, account_role, or audit_log rows created', $empCnt === 0 && $arCnt === 0 && $logCnt === 0);
    $check(
        'Scenario 2C: Unit 2 pending invitation, user_account, and customer remain byte-for-byte unchanged',
        $fetchRowByPk($connB, 'employee_invitation', 'invitation_id', (int)$fx2c['inv_ids'][0]) === $invBefore
            && $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx2c['cust_uid']) === $uaBefore
            && $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx2c['cust_cid']) === $custBefore
    );

    $assertLockFree($connB, (string)$fx2c['lock_name'], 'Scenario 2C');
} catch (Throwable $e) {
    $check('Scenario 2C: Unexpected exception', false, $e->getMessage());
} finally {
    $cleanupFixture($connA, $connB, $fx2c, 'Scenario 2C');
}

// ===========================================================================
// Scenario 3 — Role Preservation & Forged-Role Rejection
// ===========================================================================
echo "\n--- Scenario 3: Role preservation and forged-role rejection ---\n";
$fx3 = null;
try {
    $nonAssignRoleName = 'TEST_STAGE3_NONASSIGN_' . bin2hex(random_bytes(4));
    $fx3 = $seedFixture($connA, 's3', [
        'extra_roles' => [
            // 1. Existing non-assignable role in Unit 1
            ['role_name' => $nonAssignRoleName, 'business_unit_id' => $petStoreId],
            // 2. Existing non-privileged role in another unit (Unit 2)
            ['role_id' => $rolesByName['VETERINARIAN_WORKSPACE'], 'business_unit_id' => $vetClinicId],
            // 3. Already-present permitted role in target unit (Unit 1)
            ['role_id' => $rolesByName['RECEPTIONIST'], 'business_unit_id' => $petStoreId],
        ],
    ]);

    $nonAssignRoleId = (int)$fx3['extra_role_map'][$nonAssignRoleName];
    $rolesBefore = $fetchAccountRoles($connB, (int)$fx3['cust_uid']);
    $uaBefore = $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx3['cust_uid']);
    $custBefore = $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx3['cust_cid']);
    $check('Scenario 3: Seeded 3 distinct pre-existing account_role rows on customer', count($rolesBefore) === 3);

    // 3A: Forged non-assignable & cross-unit roles must fail closed (422) with zero DB mutations
    $forgedCases = [
        'non-assignable role by name' => [$nonAssignRoleName],
        'non-assignable role by ID' => [(string)$nonAssignRoleId],
        'mixed valid + non-assignable role' => ['RECEPTIONIST', $nonAssignRoleName],
        'cross-unit role (VETERINARIAN_WORKSPACE)' => ['VETERINARIAN_WORKSPACE'],
    ];
    foreach ($forgedCases as $desc => $forgedRoles) {
        $fRes = $svcA->assignExistingCustomerToUnit((int)$fx3['actor_uid'], $petStoreId, [
            'user_account_id' => (int)$fx3['cust_uid'],
            'business_unit_id' => $petStoreId,
            'position' => 'Receptionist',
            'roles' => $forgedRoles,
        ]);
        $check(
            "Scenario 3A: Forged {$desc} rejected with HTTP 422",
            $fRes['ok'] === false && $fRes['status'] === 422 && isset($fRes['errors']['roles']),
            json_encode($fRes)
        );
    }

    $empAfterForged = (int)$connB->query("SELECT COUNT(*) FROM employee WHERE user_account_id = " . (int)$fx3['cust_uid'])->fetchColumn();
    $logAfterForged = (int)$connB->query("SELECT COUNT(*) FROM audit_log WHERE log_id > " . (int)$fx3['max_audit_log_id_before'] . " AND actor_user_id = " . (int)$fx3['actor_uid'])->fetchColumn();
    $check(
        'Scenario 3A: All forged-role rejections caused zero database mutations',
        $empAfterForged === 0
            && $logAfterForged === 0
            && $fetchAccountRoles($connB, (int)$fx3['cust_uid']) === $rolesBefore
            && $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx3['cust_uid']) === $uaBefore
            && $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx3['cust_cid']) === $custBefore
    );

    // 3B: Valid Pet Store assignment (Delivery Personnel + Receptionist) preserves all 3 existing rows & inserts only missing DELIVERY_PERSONNEL
    $res = $svcA->assignExistingCustomerToUnit((int)$fx3['actor_uid'], $petStoreId, [
        'user_account_id' => (int)$fx3['cust_uid'],
        'business_unit_id' => $petStoreId,
        'position' => 'Delivery Personnel',
        'roles' => ['DELIVERY_PERSONNEL', 'RECEPTIONIST'],
    ]);
    $check(
        'Scenario 3B: Valid Unit 1 assignment succeeds (HTTP 201) and reports only missing DELIVERY_PERSONNEL inserted',
        $res['ok'] === true
            && $res['status'] === 201
            && $res['added_role_ids'] === [$rolesByName['DELIVERY_PERSONNEL']],
        json_encode($res)
    );

    $rolesAfter = $fetchAccountRoles($connB, (int)$fx3['cust_uid']);
    $preservedPrefix = array_slice($rolesAfter, 0, 3);
    $addedRole = $rolesAfter[3] ?? null;
    $check(
        'Scenario 3B: All 3 pre-existing account_role rows (non-assignable, Unit 2, Unit 1 RECEPTIONIST) preserved with identical IDs & timestamps',
        count($rolesAfter) === 4 && $preservedPrefix === $rolesBefore
    );
    $check(
        'Scenario 3B: Exactly one missing permitted role (DELIVERY_PERSONNEL, Unit 1) added without duplicating RECEPTIONIST',
        $addedRole !== null
            && (int)$addedRole['role_id'] === $rolesByName['DELIVERY_PERSONNEL']
            && (int)$addedRole['business_unit_id'] === $petStoreId
    );
    $check(
        'Scenario 3B: user_account and customer rows remain byte-for-byte unchanged',
        $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx3['cust_uid']) === $uaBefore
            && $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx3['cust_cid']) === $custBefore
    );

    $assertLockFree($connB, (string)$fx3['lock_name'], 'Scenario 3');
} catch (Throwable $e) {
    $check('Scenario 3: Unexpected exception', false, $e->getMessage());
} finally {
    $cleanupFixture($connA, $connB, $fx3, 'Scenario 3');
}

// ===========================================================================
// Scenario 4 — Genuine MySQL 8.4 Transaction Rollback & Lock Ownership Proof
// ===========================================================================
echo "\n--- Scenario 4: Genuine MySQL rollback after employee & account_role inserts ---\n";
$fx4 = null;
try {
    if (!$interceptionReady) {
        $check('Scenario 4: Statement interception prerequisite active', false, 'PDO::ATTR_STATEMENT_CLASS did not return Stage3FaultInjectingStatement');
    } else {
        $fx4 = $seedFixture($connA, 's4');
        $uaBefore = $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx4['cust_uid']);
        $custBefore = $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx4['cust_cid']);
        $rolesBefore = $fetchAccountRoles($connB, (int)$fx4['cust_uid']);

        $midTxEmpOnA = -1;
        $midTxArOnA = -1;
        $midTxEmpOnB = -1;
        $midTxArOnB = -1;
        $midTxLockOwnerOnB = null;
        $midTxLockFreeOnB = -1;
        $midTxLockGetOnB = -1;

        $connA->resetFaultState();
        $connA->faultArmed = true;
        $connA->targetSqlSubstring = 'INSERT INTO audit_log';
        $connA->onBeforeFault = static function (Stage3FaultInjectingPdo $txConn) use (
            $connB,
            $fx4,
            &$midTxEmpOnA,
            &$midTxArOnA,
            &$midTxEmpOnB,
            &$midTxArOnB,
            &$midTxLockOwnerOnB,
            &$midTxLockFreeOnB,
            &$midTxLockGetOnB
        ): void {
            $custUid = (int)$fx4['cust_uid'];
            $lockName = (string)$fx4['lock_name'];

            // Verify uncommitted InnoDB writes exist inside connA's transaction
            $sEmpA = $txConn->prepare('SELECT COUNT(*) FROM employee WHERE user_account_id = ?');
            $sEmpA->execute([$custUid]);
            $midTxEmpOnA = (int)$sEmpA->fetchColumn();
            $sEmpA->closeCursor();

            $sArA = $txConn->prepare('SELECT COUNT(*) FROM account_role WHERE user_account_id = ?');
            $sArA->execute([$custUid]);
            $midTxArOnA = (int)$sArA->fetchColumn();
            $sArA->closeCursor();

            // Verify connB cannot see uncommitted rows AND observes connA holding pc_em_ lock
            $sEmpB = $connB->prepare('SELECT COUNT(*) FROM employee WHERE user_account_id = ?');
            $sEmpB->execute([$custUid]);
            $midTxEmpOnB = (int)$sEmpB->fetchColumn();
            $sEmpB->closeCursor();

            $sArB = $connB->prepare('SELECT COUNT(*) FROM account_role WHERE user_account_id = ?');
            $sArB->execute([$custUid]);
            $midTxArOnB = (int)$sArB->fetchColumn();
            $sArB->closeCursor();

            $sUsed = $connB->prepare('SELECT IS_USED_LOCK(?)');
            $sUsed->execute([$lockName]);
            $midTxLockOwnerOnB = $sUsed->fetchColumn();
            $sUsed->closeCursor();

            $sFree = $connB->prepare('SELECT IS_FREE_LOCK(?)');
            $sFree->execute([$lockName]);
            $midTxLockFreeOnB = (int)$sFree->fetchColumn();
            $sFree->closeCursor();

            $sGet = $connB->prepare('SELECT GET_LOCK(?, 0)');
            $sGet->execute([$lockName]);
            $midTxLockGetOnB = (int)$sGet->fetchColumn();
            $sGet->closeCursor();
        };

        $res = $svcA->assignExistingCustomerToUnit((int)$fx4['actor_uid'], $petStoreId, [
            'user_account_id' => (int)$fx4['cust_uid'],
            'business_unit_id' => $petStoreId,
            'position' => 'Delivery Personnel',
            'roles' => ['DELIVERY_PERSONNEL'],
        ]);

        $check(
            'Scenario 4: Uncommitted employee & account_role rows existed on connA prior to failure and were invisible to connB',
            $midTxEmpOnA === 1 && $midTxArOnA === 1 && $midTxEmpOnB === 0 && $midTxArOnB === 0,
            "A(emp={$midTxEmpOnA},ar={$midTxArOnA}) B(emp={$midTxEmpOnB},ar={$midTxArOnB})"
        );
        $check(
            'Scenario 4: Mid-transaction advisory lock pc_em_ owned by connA and blocked on connB',
            (int)$midTxLockOwnerOnB === $connAId && $midTxLockFreeOnB === 0 && $midTxLockGetOnB === 0,
            "owner=" . var_export($midTxLockOwnerOnB, true) . ", connA={$connAId}, free={$midTxLockFreeOnB}, get={$midTxLockGetOnB}"
        );
        $check(
            'Scenario 4: Genuine MySQL 8.4 error 1406 (SQLSTATE 22001) triggered rollback and returned HTTP 500',
            $connA->interceptorInvoked === true
                && is_array($connA->lastFaultErrorInfo)
                && (string)($connA->lastFaultErrorInfo[0] ?? '') === '22001'
                && (int)($connA->lastFaultErrorInfo[1] ?? 0) === 1406
                && $res['ok'] === false
                && $res['status'] === 500
                && !$connA->inTransaction(),
            'errorInfo=' . json_encode($connA->lastFaultErrorInfo) . ', res=' . json_encode($res)
        );

        $empAfterA = (int)$connA->query("SELECT COUNT(*) FROM employee WHERE user_account_id = " . (int)$fx4['cust_uid'])->fetchColumn();
        $empAfterB = (int)$connB->query("SELECT COUNT(*) FROM employee WHERE user_account_id = " . (int)$fx4['cust_uid'])->fetchColumn();
        $rolesAfterA = $fetchAccountRoles($connA, (int)$fx4['cust_uid']);
        $rolesAfterB = $fetchAccountRoles($connB, (int)$fx4['cust_uid']);
        $logsAfterB = (int)$connB->query("SELECT COUNT(*) FROM audit_log WHERE log_id > " . (int)$fx4['max_audit_log_id_before'] . " AND actor_user_id = " . (int)$fx4['actor_uid'])->fetchColumn();

        $check(
            'Scenario 4: Both connA and connB confirm employee, account_role, and audit_log changes rolled back completely',
            $empAfterA === 0 && $empAfterB === 0 && $rolesAfterA === $rolesBefore && $rolesAfterB === $rolesBefore && $logsAfterB === 0
        );
        $check(
            'Scenario 4: user_account and customer rows remain byte-for-byte unchanged after rollback',
            $fetchRowByPk($connB, 'user_account', 'user_account_id', (int)$fx4['cust_uid']) === $uaBefore
                && $fetchRowByPk($connB, 'customer', 'customer_id', (int)$fx4['cust_cid']) === $custBefore
        );

        $assertLockFree($connB, (string)$fx4['lock_name'], 'Scenario 4');
    }
} catch (Throwable $e) {
    $check('Scenario 4: Unexpected exception', false, $e->getMessage());
} finally {
    $cleanupFixture($connA, $connB, $fx4, 'Scenario 4');
}

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
