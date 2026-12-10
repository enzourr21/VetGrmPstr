<?php
declare(strict_types=1);

/**
 * PawCariño — Migration 045 (COD Remittance Receipt Acknowledgments) MySQL 8.4 Migration Suite
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test_phase2_mysql`
 * or `vetgrpet_test_regression`). Never touches `vetgrpet_db` or `vetgrpet_test`.
 *
 * Verifies:
 *  1. `business_settings.auto_verify_cod_remittance` preservation:
 *     - Up migration 045 archives exact `1` and `0` values keyed by `business_unit_id` into
 *       `courier_cod_remittance_legacy_auto_verify_setting` without inventing rows for units
 *       that had no `business_settings` row, then drops the column and CHECK constraint.
 *     - Down migration 045 recreates the column + CHECK, restores exact `1` and `0` values
 *       (never overwriting `1` with default `0`), invents no row for units without settings,
 *       and drops the temporary archive table only after restoration succeeds.
 *  2. Legacy allocation lifecycle archival & restoration:
 *     - Default `submitted`/`pending` allocations in `submitted` batches are NOT archived and
 *       enter the new workflow open.
 *     - Legacy `completed`/`pending` allocations are archived with exact employee/timestamp
 *       references and `is_historically_closed = 0`.
 *     - Historically `verified`/closed allocations across `manual`, `auto_setting` (NULL verifier),
 *       and `manager_collection` modes are archived with exact values and `is_historically_closed = 1`.
 *     - Non-default batch statuses (`discrepancy`) archive their allocations (`is_historically_closed = 0`),
 *       and mixed `submitted` batches archive only their non-default allocations.
 *     - Zero rows are fabricated in `courier_cod_remittance_receipt_event`.
 *     - Down migration 045 restores exact lifecycle values, employee references, timestamps, and
 *       modes onto `courier_cod_remittance_allocation` and drops `courier_cod_remittance_legacy_lifecycle`
 *       only after restoration verification succeeds.
 *  3. Up and down idempotence on re-run without weakening rollback safeguards (down refuses rollback
 *     whenever any `courier_cod_remittance_receipt_event` row exists).
 *  4. Fail-closed up-migration preflight & genuine interrupted-run recovery:
 *     - Rejects 0/7 legacy columns without `courier_cod_remittance_legacy_lifecycle` (does not
 *       silently create an empty archive table).
 *     - Rejects partial legacy columns (1..6) without archive table.
 *     - Rejects partial legacy columns (1..6) with an empty/incomplete archive table.
 *     - Rejects non-monotonic partial legacy columns even when archive exists.
 *     - Rejects missing `business_settings.auto_verify_cod_remittance` without its archive table.
 *     - Recovers safely from a genuine interrupted Step 3 execution (monotonic 5/7 prefix with
 *       complete archive).
 *     - Every negative preflight test cleans up/restores state so the disposable database is never
 *       left partially mutated.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedDisposable = ['vetgrpet_test_phase2_mysql', 'vetgrpet_test_regression'];
if ($dbName === '' || !in_array($dbName, $allowedDisposable, true)) {
    fwrite(STDERR, "Refusing to run against non-disposable database: {$dbName}\n");
    exit(1);
}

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

$runSqlFile = static function (PDO $pdo, string $path): void {
    $sql = (string)file_get_contents($path);
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    $stmts = array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", (string)$sql) . "\n")));
    foreach ($stmts as $stmt) {
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }
};

$expectSqlState45000 = static function (callable $fn, string $expectedSubstr = ''): array {
    try {
        $fn();
        return ['rejected' => false, 'state' => '', 'message' => 'no exception thrown'];
    } catch (PDOException $e) {
        $state = (string)($e->errorInfo[0] ?? $e->getCode());
        $msg = $e->getMessage();
        $matchesState = ($state === '45000');
        $matchesSubstr = ($expectedSubstr === '' || stripos($msg, $expectedSubstr) !== false);
        return [
            'rejected' => $matchesState && $matchesSubstr,
            'state' => $state,
            'message' => $msg,
        ];
    }
};

$hasColumn = static function (PDO $pdo, string $table, string $col): bool {
    $s = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $s->execute([$table, $col]);
    return (int)$s->fetchColumn() > 0;
};

$hasTable = static function (PDO $pdo, string $table): bool {
    $s = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $s->execute([$table]);
    return (int)$s->fetchColumn() > 0;
};

$hasCheck = static function (PDO $pdo, string $table, string $constraint): bool {
    $s = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ?
           AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'CHECK'"
    );
    $s->execute([$table, $constraint]);
    return (int)$s->fetchColumn() > 0;
};

$hasForeignKey = static function (PDO $pdo, string $table, string $constraint): bool {
    $s = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ?
           AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    );
    $s->execute([$table, $constraint]);
    return (int)$s->fetchColumn() > 0;
};

$hasIndex = static function (PDO $pdo, string $table, string $indexName): bool {
    $s = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
    );
    $s->execute([$table, $indexName]);
    return (int)$s->fetchColumn() > 0;
};

$getColumnType = static function (PDO $pdo, string $table, string $col): string {
    $s = $pdo->prepare(
        'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $s->execute([$table, $col]);
    return strtolower((string)($s->fetchColumn() ?: ''));
};

$countLegacyAllocCols = static function (PDO $pdo): int {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'courier_cod_remittance_allocation'
           AND COLUMN_NAME IN (
               'handover_status','completed_by_employee_id','completed_at',
               'verification_status','verified_by_employee_id','verified_at','verification_mode'
           )"
    )->fetchColumn();
};

$pre045SchemaIssues = static function (PDO $pdo) use (
    $hasColumn,
    $hasTable,
    $hasCheck,
    $hasForeignKey,
    $hasIndex,
    $getColumnType,
    $countLegacyAllocCols
): array {
    $issues = [];
    if (!$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')) {
        $issues[] = 'missing:business_settings.auto_verify_cod_remittance';
    }
    if (!$hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')) {
        $issues[] = 'missing:chk_biz_settings_auto_verify_bool';
    }
    $legCols = $countLegacyAllocCols($pdo);
    if ($legCols !== 7) {
        $issues[] = "legacy_alloc_cols={$legCols} (expected 7)";
    }
    foreach ([
        'chk_cod_alloc_handover_tuple',
        'chk_cod_alloc_verification_tuple',
        'chk_cod_alloc_verification_mode_actor',
    ] as $chk) {
        if (!$hasCheck($pdo, 'courier_cod_remittance_allocation', $chk)) {
            $issues[] = "missing_check:{$chk}";
        }
    }
    foreach (['fk_cod_alloc_completed_emp', 'fk_cod_alloc_verified_emp'] as $fk) {
        if (!$hasForeignKey($pdo, 'courier_cod_remittance_allocation', $fk)) {
            $issues[] = "missing_fk:{$fk}";
        }
    }
    foreach ([
        'idx_cod_alloc_remit_lifecycle',
        'idx_cod_alloc_completed_emp',
        'idx_cod_alloc_verified_emp',
    ] as $idx) {
        if (!$hasIndex($pdo, 'courier_cod_remittance_allocation', $idx)) {
            $issues[] = "missing_index:{$idx}";
        }
    }
    if ($hasIndex($pdo, 'courier_cod_remittance_allocation', 'uk_cod_alloc_id_remit_bu')) {
        $issues[] = 'unexpected_index:uk_cod_alloc_id_remit_bu';
    }
    if (!$hasCheck($pdo, 'courier_cod_remittance', 'chk_cod_remit_header_verified_tuple')) {
        $issues[] = 'missing_check:chk_cod_remit_header_verified_tuple';
    }
    $hdrEnum = $getColumnType($pdo, 'courier_cod_remittance', 'remittance_status');
    if (str_contains($hdrEnum, "'received'")) {
        $issues[] = "unexpected_enum_received:{$hdrEnum}";
    }
    foreach ([
        'courier_cod_remittance_receipt_event',
        'courier_cod_remittance_legacy_lifecycle',
        'courier_cod_remittance_legacy_lifecycle_manifest',
        'courier_cod_remittance_legacy_auto_verify_setting',
    ] as $tbl) {
        if ($hasTable($pdo, $tbl)) {
            $issues[] = "unexpected_table:{$tbl}";
        }
    }
    return $issues;
};

$post045SchemaIssues = static function (PDO $pdo) use (
    $hasColumn,
    $hasTable,
    $hasCheck,
    $hasForeignKey,
    $hasIndex,
    $getColumnType,
    $countLegacyAllocCols
): array {
    $issues = [];
    if ($hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')) {
        $issues[] = 'unexpected:business_settings.auto_verify_cod_remittance';
    }
    if ($hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')) {
        $issues[] = 'unexpected_check:chk_biz_settings_auto_verify_bool';
    }
    $legCols = $countLegacyAllocCols($pdo);
    if ($legCols !== 0) {
        $issues[] = "legacy_alloc_cols={$legCols} (expected 0)";
    }
    foreach ([
        'chk_cod_alloc_handover_tuple',
        'chk_cod_alloc_verification_tuple',
        'chk_cod_alloc_verification_mode_actor',
    ] as $chk) {
        if ($hasCheck($pdo, 'courier_cod_remittance_allocation', $chk)) {
            $issues[] = "unexpected_check:{$chk}";
        }
    }
    foreach (['fk_cod_alloc_completed_emp', 'fk_cod_alloc_verified_emp'] as $fk) {
        if ($hasForeignKey($pdo, 'courier_cod_remittance_allocation', $fk)) {
            $issues[] = "unexpected_fk:{$fk}";
        }
    }
    foreach ([
        'idx_cod_alloc_remit_lifecycle',
        'idx_cod_alloc_completed_emp',
        'idx_cod_alloc_verified_emp',
    ] as $idx) {
        if ($hasIndex($pdo, 'courier_cod_remittance_allocation', $idx)) {
            $issues[] = "unexpected_index:{$idx}";
        }
    }
    if (!$hasIndex($pdo, 'courier_cod_remittance_allocation', 'uk_cod_alloc_id_remit_bu')) {
        $issues[] = 'missing_index:uk_cod_alloc_id_remit_bu';
    }
    if (!$hasCheck($pdo, 'courier_cod_remittance', 'chk_cod_remit_header_verified_tuple')) {
        $issues[] = 'missing_check:chk_cod_remit_header_verified_tuple';
    }
    $hdrEnum = $getColumnType($pdo, 'courier_cod_remittance', 'remittance_status');
    if (!str_contains($hdrEnum, "'received'")) {
        $issues[] = "missing_enum_received:{$hdrEnum}";
    }
    foreach ([
        'courier_cod_remittance_receipt_event',
        'courier_cod_remittance_legacy_lifecycle',
        'courier_cod_remittance_legacy_lifecycle_manifest',
        'courier_cod_remittance_legacy_auto_verify_setting',
    ] as $tbl) {
        if (!$hasTable($pdo, $tbl)) {
            $issues[] = "missing_table:{$tbl}";
        }
    }
    return $issues;
};

$dropPreflightRoutines = static function (PDO $pdo): void {
    $pdo->exec('DROP PROCEDURE IF EXISTS _p_mig_045_preflight');
    $pdo->exec('DROP PROCEDURE IF EXISTS _p_down_045_preflight');
};

$countPreflightRoutines = static function (PDO $pdo): int {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.ROUTINES
         WHERE ROUTINE_SCHEMA = DATABASE()
           AND ROUTINE_NAME IN ('_p_mig_045_preflight', '_p_down_045_preflight')"
    )->fetchColumn();
};

$migUp = dirname(__DIR__) . '/database/migrations/045_cod_remittance_receipt_acknowledgments.sql';
$migDown = dirname(__DIR__) . '/database/migrations/down/045_cod_remittance_receipt_acknowledgments.down.sql';

$suffix = bin2hex(random_bytes(4));
$tmpArchBak = "_tmp_m045_arch_{$suffix}";
$tmpAvBak = "_tmp_m045_av_{$suffix}";
$tmpManBak = "_tmp_m045_man_{$suffix}";
$originallyApplied = false;
$cleanupFailed = false;
$baselineBusinessSettings = null;
$baselinePost045AvValues = null;
$baselineRemittanceHeaders = null;

$snapshotAllBusinessSettings = static function (PDO $pdo) use ($hasColumn): array {
    $includeAutoVerify = $hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance');
    $cols = $includeAutoVerify
        ? 'setting_id, business_unit_id, business_name, business_email, contact_number,
           cod_enabled, auto_verify_cod_remittance, gcash_mobile, gcash_verified, maya_mobile, maya_verified'
        : 'setting_id, business_unit_id, business_name, business_email, contact_number,
           cod_enabled, gcash_mobile, gcash_verified, maya_mobile, maya_verified';
    return $pdo->query("SELECT {$cols} FROM business_settings ORDER BY setting_id")->fetchAll(PDO::FETCH_ASSOC);
};

$snapshotAvArchiveValues = static function (PDO $pdo): array {
    return $pdo->query(
        'SELECT business_unit_id, auto_verify_cod_remittance
         FROM courier_cod_remittance_legacy_auto_verify_setting
         ORDER BY business_unit_id'
    )->fetchAll(PDO::FETCH_ASSOC);
};

$snapshotAllRemittanceHeaders = static function (PDO $pdo): array {
    return $pdo->query(
        'SELECT remittance_id, remittance_status, expected_total, verified_total,
                verified_by_employee_id, verified_at
         FROM courier_cod_remittance
         ORDER BY remittance_id'
    )->fetchAll(PDO::FETCH_ASSOC);
};

$snapshotFullAvArchive = static function (PDO $pdo): array {
    return $pdo->query(
        'SELECT business_unit_id, auto_verify_cod_remittance, archived_at
         FROM courier_cod_remittance_legacy_auto_verify_setting
         ORDER BY business_unit_id'
    )->fetchAll(PDO::FETCH_ASSOC);
};

$snapshotFullLegacyArchive = static function (PDO $pdo): array {
    return $pdo->query(
        'SELECT allocation_id, remittance_id, business_unit_id, legacy_batch_status,
                legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
                legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
                legacy_verification_mode, is_historically_closed, archived_at
         FROM courier_cod_remittance_legacy_lifecycle
         ORDER BY allocation_id'
    )->fetchAll(PDO::FETCH_ASSOC);
};

$snapshotFullLegacyManifest = static function (PDO $pdo): array {
    return $pdo->query(
        'SELECT allocation_id, remittance_id, business_unit_id, expected_historically_closed, recorded_at
         FROM courier_cod_remittance_legacy_lifecycle_manifest
         ORDER BY allocation_id'
    )->fetchAll(PDO::FETCH_ASSOC);
};

$cleanupUnits = [];
$cleanupBranches = [];
$cleanupUsers = [];
$cleanupCustomers = [];
$cleanupEmployees = [];
$cleanupOrders = [];
$cleanupPayments = [];
$cleanupRemittances = [];

try {
    $originallyApplied = !$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance');

    // Capture exact original baseline business data BEFORE any migration runs
    // (includes auto_verify_cod_remittance when initially pre-045, or archived values when initially post-045)
    $baselineBusinessSettings = $snapshotAllBusinessSettings($pdo);
    $baselineRemittanceHeaders = $snapshotAllRemittanceHeaders($pdo);
    if ($originallyApplied && $hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')) {
        $baselinePost045AvValues = $snapshotAvArchiveValues($pdo);
    }

    // Start from clean pre-045 schema state (requires zero recorded receipt events in disposable DB)
    if ($originallyApplied) {
        $runSqlFile($pdo, $migDown);
    }

    $baselineIssues = $pre045SchemaIssues($pdo);
    $baselineOk = ($baselineIssues === []);

    check(
        'Pre-045 baseline matches complete expected schema (auto_verify column + CHECK, 7 legacy allocation columns/CHECKs/FKs/indexes, header CHECK/ENUM, no 045 tables)',
        $baselineOk,
        'issues=' . json_encode($baselineIssues)
    );
    if (!$baselineOk) {
        throw new RuntimeException('Aborting suite: disposable database is not in a valid pre-045 baseline state.');
    }

    // =========================================================================
    // 1. Seed synthetic business units (auto_verify = 1, 0, and no settings row)
    // =========================================================================
    $insBu = $pdo->prepare("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES (?, 'active')");

    $insBu->execute(["Mig045 AutoVerify ON {$suffix}"]);
    $unitOn = (int)$pdo->lastInsertId();
    $cleanupUnits[] = $unitOn;

    $insBu->execute(["Mig045 AutoVerify OFF {$suffix}"]);
    $unitOff = (int)$pdo->lastInsertId();
    $cleanupUnits[] = $unitOff;

    $insBu->execute(["Mig045 NoSettings {$suffix}"]);
    $unitNone = (int)$pdo->lastInsertId();
    $cleanupUnits[] = $unitNone;

    $insBs = $pdo->prepare(
        'INSERT INTO business_settings (business_unit_id, business_name, business_email, contact_number, cod_enabled, auto_verify_cod_remittance)
         VALUES (?, ?, ?, ?, 1, ?)'
    );
    $insBs->execute([$unitOn, "Mig045 On {$suffix}", "m045on_{$suffix}@test.invalid", '09170004501', 1]);
    $insBs->execute([$unitOff, "Mig045 Off {$suffix}", "m045off_{$suffix}@test.invalid", '09170004502', 0]);

    // =========================================================================
    // 2. Seed synthetic pre-045 COD remittance batches & allocations covering all archival rules
    // =========================================================================
    $pdo->prepare("INSERT INTO branch (business_unit_id, branch_name, branch_status) VALUES (?, ?, 'active')")
        ->execute([$unitOn, "Mig045 Branch {$suffix}"]);
    $branchId = (int)$pdo->lastInsertId();
    $cleanupBranches[] = $branchId;

    $createUser = static function (string $tag) use ($pdo, $suffix, &$cleanupUsers): int {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, 'hash', 'active')")
            ->execute(["m045_{$tag}_{$suffix}@test.invalid"]);
        $uid = (int)$pdo->lastInsertId();
        $cleanupUsers[] = $uid;
        return $uid;
    };

    $custUid = $createUser('cust');
    $pdo->prepare('INSERT INTO customer (user_account_id, first_name, last_name) VALUES (?, ?, ?)')
        ->execute([$custUid, 'Mig045', 'Customer']);
    $custId = (int)$pdo->lastInsertId();
    $cleanupCustomers[] = $custId;

    $createEmp = static function (string $tag) use ($pdo, $unitOn, $createUser, &$cleanupEmployees): array {
        $uid = $createUser($tag);
        $pdo->prepare(
            "INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status)
             VALUES (?, ?, 'Mig045', ?, ?, 'active')"
        )->execute([$uid, $unitOn, $tag, $tag]);
        $empId = (int)$pdo->lastInsertId();
        $cleanupEmployees[] = $empId;
        return [$uid, $empId];
    };

    [$uidCourier, $empCourier] = $createEmp('courier');
    [$uidRec, $empRec] = $createEmp('receptionist');
    [$uidMgr, $empMgr] = $createEmp('manager');

    $createCompletedCodOrderAndPayment = static function (string $subtotal, string $fee) use (
        $pdo,
        $custId,
        $unitOn,
        $branchId,
        $empCourier,
        &$cleanupOrders,
        &$cleanupPayments
    ): array {
        $total = number_format((float)$subtotal + (float)$fee, 2, '.', '');
        $pdo->prepare(
            "INSERT INTO customer_order
             (customer_id, business_unit_id, branch_id, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount)
             VALUES (?, ?, ?, 'delivery', 'completed', ?, ?, ?)"
        )->execute([$custId, $unitOn, $branchId, $subtotal, $fee, $total]);
        $orderId = (int)$pdo->lastInsertId();
        $cleanupOrders[] = $orderId;

        $pdo->prepare(
            "INSERT INTO payment
             (order_id, payment_type, amount, payment_date, payment_method, payment_status, collection_channel, collected_by_employee_id, collected_at)
             VALUES (?, 'payment', ?, '2026-01-10 08:00:00', 'cod', 'completed', 'courier_cod', ?, '2026-01-10 08:00:00')"
        )->execute([$orderId, $total, $empCourier]);
        $paymentId = (int)$pdo->lastInsertId();
        $cleanupPayments[] = $paymentId;

        return ['order_id' => $orderId, 'payment_id' => $paymentId, 'subtotal' => $subtotal];
    };

    $createBatch = static function (
        string $refTag,
        string $expectedTotal,
        string $status,
        ?string $verifiedTotal = null,
        ?int $verifiedByEmpId = null,
        ?string $verifiedAt = null
    ) use ($pdo, $suffix, $unitOn, $empCourier, &$cleanupRemittances): int {
        $pdo->prepare(
            "INSERT INTO courier_cod_remittance
             (remittance_reference, business_unit_id, courier_employee_id, expected_total, remitted_total, verified_total,
              remittance_status, submitted_at, verified_by_employee_id, verified_at, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, '2026-01-10 08:05:00', ?, ?, ?)"
        )->execute([
            "RMT-M045-{$refTag}-{$suffix}",
            $unitOn,
            $empCourier,
            $expectedTotal,
            $expectedTotal,
            $verifiedTotal,
            $status,
            $verifiedByEmpId,
            $verifiedAt,
            "Mig045 test batch {$refTag}",
        ]);
        $remitId = (int)$pdo->lastInsertId();
        $cleanupRemittances[] = $remitId;
        return $remitId;
    };

    $createAlloc = static function (
        int $remitId,
        array $op,
        string $handoverStatus,
        ?int $completedByEmpId,
        ?string $completedAt,
        string $verificationStatus,
        ?int $verifiedByEmpId,
        ?string $verifiedAt,
        ?string $verificationMode
    ) use ($pdo, $unitOn): int {
        $pdo->prepare(
            "INSERT INTO courier_cod_remittance_allocation
             (remittance_id, payment_id, order_id, business_unit_id, expected_amount, allocated_amount, allocation_status,
              handover_status, completed_by_employee_id, completed_at,
              verification_status, verified_by_employee_id, verified_at, verification_mode)
             VALUES (?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $remitId,
            $op['payment_id'],
            $op['order_id'],
            $unitOn,
            $op['subtotal'],
            $op['subtotal'],
            $handoverStatus,
            $completedByEmpId,
            $completedAt,
            $verificationStatus,
            $verifiedByEmpId,
            $verifiedAt,
            $verificationMode,
        ]);
        return (int)$pdo->lastInsertId();
    };

    // Case A: Default submitted/pending allocation in submitted batch (must NOT be archived)
    $opDefault = $createCompletedCodOrderAndPayment('100.00', '50.00');
    $batchDefault = $createBatch('DEF', '100.00', 'submitted');
    $allocDefault = $createAlloc($batchDefault, $opDefault, 'submitted', null, null, 'pending', null, null, null);

    // Case B: Legacy completed/pending allocation in completed batch (archived, is_historically_closed = 0)
    $opCompPend = $createCompletedCodOrderAndPayment('120.00', '50.00');
    $batchCompPend = $createBatch('CP', '120.00', 'completed');
    $allocCompPend = $createAlloc(
        $batchCompPend,
        $opCompPend,
        'completed',
        $empRec,
        '2026-01-10 08:15:00',
        'pending',
        null,
        null,
        null
    );

    // Case C: Historically verified/closed batch with all 3 verification_mode variants (is_historically_closed = 1)
    $opVerManual = $createCompletedCodOrderAndPayment('150.00', '50.00');
    $opVerAuto = $createCompletedCodOrderAndPayment('160.00', '50.00');
    $opVerMgrCol = $createCompletedCodOrderAndPayment('170.00', '50.00');
    $batchVerified = $createBatch('VER', '480.00', 'verified', '480.00', $empMgr, '2026-01-11 09:30:00');
    $allocVerManual = $createAlloc(
        $batchVerified,
        $opVerManual,
        'completed',
        $empRec,
        '2026-01-11 09:00:00',
        'verified',
        $empMgr,
        '2026-01-11 09:30:00',
        'manual'
    );
    $allocVerAuto = $createAlloc(
        $batchVerified,
        $opVerAuto,
        'completed',
        $empRec,
        '2026-01-11 09:05:00',
        'verified',
        null,
        '2026-01-11 09:05:00',
        'auto_setting'
    );
    $allocVerMgrCol = $createAlloc(
        $batchVerified,
        $opVerMgrCol,
        'completed',
        $empMgr,
        '2026-01-11 09:10:00',
        'verified',
        $empMgr,
        '2026-01-11 09:10:00',
        'manager_collection'
    );

    // Case D: Non-default batch status ('discrepancy') with default allocation columns (archived via batch rule, is_historically_closed = 0)
    $opDiscrep = $createCompletedCodOrderAndPayment('180.00', '50.00');
    $batchDiscrep = $createBatch('DISC', '180.00', 'discrepancy');
    $allocDiscrep = $createAlloc($batchDiscrep, $opDiscrep, 'submitted', null, null, 'pending', null, null, null);

    // Case E: Mixed submitted batch containing both an untouched default allocation (not archived) and a completed/pending allocation (archived)
    $opMixedOpen = $createCompletedCodOrderAndPayment('190.00', '50.00');
    $opMixedComp = $createCompletedCodOrderAndPayment('210.00', '50.00');
    $batchMixed = $createBatch('MIX', '400.00', 'submitted');
    $allocMixedOpen = $createAlloc($batchMixed, $opMixedOpen, 'submitted', null, null, 'pending', null, null, null);
    $allocMixedComp = $createAlloc(
        $batchMixed,
        $opMixedComp,
        'completed',
        $empRec,
        '2026-01-12 10:00:00',
        'pending',
        null,
        null,
        null
    );

    $allSeededAllocIds = [
        $allocDefault,
        $allocCompPend,
        $allocVerManual,
        $allocVerAuto,
        $allocVerMgrCol,
        $allocDiscrep,
        $allocMixedOpen,
        $allocMixedComp,
    ];
    $allocInList = implode(',', $allSeededAllocIds);

    $fetchArchiveMap = static function (PDO $pdo, string $inList): array {
        $rows = $pdo->query(
            "SELECT allocation_id, remittance_id, business_unit_id, legacy_batch_status,
                    legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
                    legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
                    legacy_verification_mode, is_historically_closed
             FROM courier_cod_remittance_legacy_lifecycle
             WHERE allocation_id IN ({$inList})"
        )->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['allocation_id']] = $r;
        }
        return $map;
    };

    $fetchLiveAllocMap = static function (PDO $pdo, string $inList): array {
        $rows = $pdo->query(
            "SELECT allocation_id, handover_status, completed_by_employee_id, completed_at,
                    verification_status, verified_by_employee_id, verified_at, verification_mode
             FROM courier_cod_remittance_allocation
             WHERE allocation_id IN ({$inList})"
        )->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['allocation_id']] = $r;
        }
        return $map;
    };

    $assertArchiveMatches = static function (array $arch) use (
        $allocDefault,
        $allocCompPend,
        $allocVerManual,
        $allocVerAuto,
        $allocVerMgrCol,
        $allocDiscrep,
        $allocMixedOpen,
        $allocMixedComp,
        $empRec,
        $empMgr
    ): bool {
        if (isset($arch[$allocDefault]) || isset($arch[$allocMixedOpen])) {
            return false;
        }
        $cp = $arch[$allocCompPend] ?? null;
        $vm = $arch[$allocVerManual] ?? null;
        $va = $arch[$allocVerAuto] ?? null;
        $vc = $arch[$allocVerMgrCol] ?? null;
        $di = $arch[$allocDiscrep] ?? null;
        $mc = $arch[$allocMixedComp] ?? null;
        if (!$cp || !$vm || !$va || !$vc || !$di || !$mc) {
            return false;
        }
        return $cp['legacy_batch_status'] === 'completed'
            && $cp['legacy_handover_status'] === 'completed'
            && (int)$cp['legacy_completed_by_employee_id'] === $empRec
            && $cp['legacy_completed_at'] === '2026-01-10 08:15:00'
            && $cp['legacy_verification_status'] === 'pending'
            && $cp['legacy_verified_by_employee_id'] === null
            && $cp['legacy_verified_at'] === null
            && $cp['legacy_verification_mode'] === null
            && (int)$cp['is_historically_closed'] === 0
            && $vm['legacy_batch_status'] === 'verified'
            && $vm['legacy_handover_status'] === 'completed'
            && (int)$vm['legacy_completed_by_employee_id'] === $empRec
            && $vm['legacy_completed_at'] === '2026-01-11 09:00:00'
            && $vm['legacy_verification_status'] === 'verified'
            && (int)$vm['legacy_verified_by_employee_id'] === $empMgr
            && $vm['legacy_verified_at'] === '2026-01-11 09:30:00'
            && $vm['legacy_verification_mode'] === 'manual'
            && (int)$vm['is_historically_closed'] === 1
            && $va['legacy_batch_status'] === 'verified'
            && $va['legacy_handover_status'] === 'completed'
            && (int)$va['legacy_completed_by_employee_id'] === $empRec
            && $va['legacy_completed_at'] === '2026-01-11 09:05:00'
            && $va['legacy_verification_status'] === 'verified'
            && $va['legacy_verified_by_employee_id'] === null
            && $va['legacy_verified_at'] === '2026-01-11 09:05:00'
            && $va['legacy_verification_mode'] === 'auto_setting'
            && (int)$va['is_historically_closed'] === 1
            && $vc['legacy_batch_status'] === 'verified'
            && $vc['legacy_handover_status'] === 'completed'
            && (int)$vc['legacy_completed_by_employee_id'] === $empMgr
            && $vc['legacy_completed_at'] === '2026-01-11 09:10:00'
            && $vc['legacy_verification_status'] === 'verified'
            && (int)$vc['legacy_verified_by_employee_id'] === $empMgr
            && $vc['legacy_verified_at'] === '2026-01-11 09:10:00'
            && $vc['legacy_verification_mode'] === 'manager_collection'
            && (int)$vc['is_historically_closed'] === 1
            && $di['legacy_batch_status'] === 'discrepancy'
            && $di['legacy_handover_status'] === 'submitted'
            && $di['legacy_completed_by_employee_id'] === null
            && $di['legacy_verification_status'] === 'pending'
            && (int)$di['is_historically_closed'] === 0
            && $mc['legacy_batch_status'] === 'submitted'
            && $mc['legacy_handover_status'] === 'completed'
            && (int)$mc['legacy_completed_by_employee_id'] === $empRec
            && $mc['legacy_completed_at'] === '2026-01-12 10:00:00'
            && $mc['legacy_verification_status'] === 'pending'
            && (int)$mc['is_historically_closed'] === 0;
    };

    $assertLiveRestored = static function (array $live) use (
        $allocDefault,
        $allocCompPend,
        $allocVerManual,
        $allocVerAuto,
        $allocVerMgrCol,
        $allocDiscrep,
        $allocMixedOpen,
        $allocMixedComp,
        $empRec,
        $empMgr
    ): bool {
        $d = $live[$allocDefault] ?? null;
        $cp = $live[$allocCompPend] ?? null;
        $vm = $live[$allocVerManual] ?? null;
        $va = $live[$allocVerAuto] ?? null;
        $vc = $live[$allocVerMgrCol] ?? null;
        $di = $live[$allocDiscrep] ?? null;
        $mo = $live[$allocMixedOpen] ?? null;
        $mc = $live[$allocMixedComp] ?? null;
        if (!$d || !$cp || !$vm || !$va || !$vc || !$di || !$mo || !$mc) {
            return false;
        }
        return $d['handover_status'] === 'submitted' && $d['verification_status'] === 'pending'
            && $d['completed_by_employee_id'] === null && $d['verified_by_employee_id'] === null
            && $cp['handover_status'] === 'completed' && (int)$cp['completed_by_employee_id'] === $empRec
            && $cp['completed_at'] === '2026-01-10 08:15:00' && $cp['verification_status'] === 'pending'
            && $cp['verified_by_employee_id'] === null && $cp['verification_mode'] === null
            && $vm['handover_status'] === 'completed' && (int)$vm['completed_by_employee_id'] === $empRec
            && $vm['completed_at'] === '2026-01-11 09:00:00' && $vm['verification_status'] === 'verified'
            && (int)$vm['verified_by_employee_id'] === $empMgr && $vm['verified_at'] === '2026-01-11 09:30:00'
            && $vm['verification_mode'] === 'manual'
            && $va['handover_status'] === 'completed' && (int)$va['completed_by_employee_id'] === $empRec
            && $va['completed_at'] === '2026-01-11 09:05:00' && $va['verification_status'] === 'verified'
            && $va['verified_by_employee_id'] === null && $va['verified_at'] === '2026-01-11 09:05:00'
            && $va['verification_mode'] === 'auto_setting'
            && $vc['handover_status'] === 'completed' && (int)$vc['completed_by_employee_id'] === $empMgr
            && $vc['completed_at'] === '2026-01-11 09:10:00' && $vc['verification_status'] === 'verified'
            && (int)$vc['verified_by_employee_id'] === $empMgr && $vc['verified_at'] === '2026-01-11 09:10:00'
            && $vc['verification_mode'] === 'manager_collection'
            && $di['handover_status'] === 'submitted' && $di['verification_status'] === 'pending'
            && $mo['handover_status'] === 'submitted' && $mo['verification_status'] === 'pending'
            && $mc['handover_status'] === 'completed' && (int)$mc['completed_by_employee_id'] === $empRec
            && $mc['completed_at'] === '2026-01-12 10:00:00' && $mc['verification_status'] === 'pending';
    };

    // =========================================================================
    // 3. Run UP migration 045 — verify auto_verify + lifecycle archive + zero fabricated events
    // =========================================================================
    $runSqlFile($pdo, $migUp);

    $archStmt = $pdo->prepare(
        'SELECT business_unit_id, auto_verify_cod_remittance
         FROM courier_cod_remittance_legacy_auto_verify_setting
         WHERE business_unit_id IN (?, ?, ?)'
    );
    $archStmt->execute([$unitOn, $unitOff, $unitNone]);
    $archivedByUnit = [];
    foreach ($archStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $archivedByUnit[(int)$row['business_unit_id']] = (int)$row['auto_verify_cod_remittance'];
    }

    check(
        'Up migration 045 drops auto_verify_cod_remittance + CHECK and archives exact 1 and 0 values per business_unit_id without inventing a row for Unit C',
        !$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
            && !$hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')
            && $hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
            && ($archivedByUnit[$unitOn] ?? null) === 1
            && ($archivedByUnit[$unitOff] ?? null) === 0
            && !array_key_exists($unitNone, $archivedByUnit),
        'archived=' . json_encode($archivedByUnit)
    );

    $archMap = $fetchArchiveMap($pdo, $allocInList);
    $eventCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id IN ({$allocInList})"
    )->fetchColumn();

    $post045Issues = $post045SchemaIssues($pdo);

    check(
        'Up migration 045 establishes complete post-045 schema, archives exact non-default/completed/verified/discrepancy rows with closure flags, leaves default submitted/pending unarchived, and fabricates zero receipt events',
        $post045Issues === []
            && $eventCount === 0
            && $assertArchiveMatches($archMap),
        'issues=' . json_encode($post045Issues) . ' events=' . $eventCount . ' archKeys=' . json_encode(array_keys($archMap))
    );

    // =========================================================================
    // 4. Re-run UP migration 045 idempotently
    // =========================================================================
    $runSqlFile($pdo, $migUp);

    $archStmt->execute([$unitOn, $unitOff, $unitNone]);
    $archivedAfterRerun = [];
    foreach ($archStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $archivedAfterRerun[(int)$row['business_unit_id']] = (int)$row['auto_verify_cod_remittance'];
    }
    $archMapRerun = $fetchArchiveMap($pdo, $allocInList);
    $eventCountRerun = (int)$pdo->query(
        "SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id IN ({$allocInList})"
    )->fetchColumn();

    check(
        'Re-running up migration 045 is idempotent and preserves archived auto_verify and legacy lifecycle data with zero fabricated events',
        ($archivedAfterRerun[$unitOn] ?? null) === 1
            && ($archivedAfterRerun[$unitOff] ?? null) === 0
            && !array_key_exists($unitNone, $archivedAfterRerun)
            && $eventCountRerun === 0
            && $assertArchiveMatches($archMapRerun)
    );

    // =========================================================================
    // 5. Preflight Hardening (Post-045 states): missing/empty/partial lifecycle & auto_verify archives
    // =========================================================================
    $seededBatchInList = implode(',', [$batchDefault, $batchCompPend, $batchVerified, $batchDiscrep, $batchMixed]);
    $capturePost045DataSnapshot = static function (PDO $pdo) use ($hasTable, $seededBatchInList): array {
        $snap = [
            'bs_count' => (int)$pdo->query('SELECT COUNT(*) FROM business_settings')->fetchColumn(),
            'receipt_events' => $hasTable($pdo, 'courier_cod_remittance_receipt_event')
                ? (int)$pdo->query('SELECT COUNT(*) FROM courier_cod_remittance_receipt_event')->fetchColumn()
                : -1,
            'batch_statuses' => $pdo->query(
                "SELECT remittance_id, remittance_status
                 FROM courier_cod_remittance
                 WHERE remittance_id IN ({$seededBatchInList})
                 ORDER BY remittance_id"
            )->fetchAll(PDO::FETCH_ASSOC),
            'av_rows' => $hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
                ? $pdo->query(
                    'SELECT business_unit_id, auto_verify_cod_remittance
                     FROM courier_cod_remittance_legacy_auto_verify_setting
                     ORDER BY business_unit_id'
                )->fetchAll(PDO::FETCH_ASSOC)
                : null,
            'leg_rows' => $hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')
                ? $pdo->query(
                    'SELECT allocation_id, legacy_batch_status, legacy_handover_status, legacy_verification_status
                     FROM courier_cod_remittance_legacy_lifecycle
                     ORDER BY allocation_id'
                )->fetchAll(PDO::FETCH_ASSOC)
                : null,
            'man_rows' => $hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle_manifest')
                ? $pdo->query(
                    'SELECT allocation_id, remittance_id, business_unit_id, expected_historically_closed
                     FROM courier_cod_remittance_legacy_lifecycle_manifest
                     ORDER BY allocation_id'
                )->fetchAll(PDO::FETCH_ASSOC)
                : null,
        ];
        return $snap;
    };

    $restoreExactLegacyManifest = static function (
        PDO $pdo,
        string $bakTable,
        array $expectedMan,
        array $expectedLeg,
        string $label
    ) use (
        $hasTable,
        $dropPreflightRoutines,
        $post045SchemaIssues,
        $snapshotFullLegacyManifest,
        $snapshotFullLegacyArchive,
        &$cleanupFailed
    ): void {
        try {
            if (!$hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle_manifest')) {
                $pdo->exec(
                    "CREATE TABLE courier_cod_remittance_legacy_lifecycle_manifest (
                        allocation_id BIGINT UNSIGNED PRIMARY KEY,
                        remittance_id BIGINT UNSIGNED NOT NULL,
                        business_unit_id INT UNSIGNED NOT NULL,
                        expected_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                        recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_cod_legacy_manifest_remit (remittance_id),
                        CONSTRAINT chk_cod_legacy_manifest_closed_bool CHECK (expected_historically_closed IN (0, 1)),
                        CONSTRAINT fk_cod_legacy_manifest_alloc FOREIGN KEY (allocation_id) REFERENCES courier_cod_remittance_allocation (allocation_id) ON DELETE RESTRICT,
                        CONSTRAINT fk_cod_legacy_manifest_remit FOREIGN KEY (remittance_id) REFERENCES courier_cod_remittance (remittance_id) ON DELETE RESTRICT,
                        CONSTRAINT fk_cod_legacy_manifest_bu FOREIGN KEY (business_unit_id) REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
                );
            }
            $pdo->exec('DELETE FROM courier_cod_remittance_legacy_lifecycle_manifest');
            $pdo->exec("INSERT INTO courier_cod_remittance_legacy_lifecycle_manifest SELECT * FROM `{$bakTable}`");
            $pdo->exec("DROP TABLE IF EXISTS `{$bakTable}`");
            $dropPreflightRoutines($pdo);

            $issues = $post045SchemaIssues($pdo);
            $actualMan = $snapshotFullLegacyManifest($pdo);
            $actualLeg = $snapshotFullLegacyArchive($pdo);
            if ($issues !== [] || $actualMan !== $expectedMan || $actualLeg !== $expectedLeg) {
                throw new RuntimeException(
                    "Exact legacy lifecycle manifest restoration mismatch after {$label}: schema="
                    . json_encode($issues)
                    . ' manMatch=' . (int)($actualMan === $expectedMan)
                    . ' legMatch=' . (int)($actualLeg === $expectedLeg)
                );
            }
        } catch (Throwable $e) {
            $cleanupFailed = true;
            throw $e;
        }
    };

    $restoreExactAvArchive = static function (
        PDO $pdo,
        string $bakTable,
        array $expectedAv,
        array $expectedBs,
        string $label
    ) use (
        $hasTable,
        $dropPreflightRoutines,
        $post045SchemaIssues,
        $snapshotFullAvArchive,
        $snapshotAllBusinessSettings,
        &$cleanupFailed
    ): void {
        try {
            if (!$hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')) {
                $pdo->exec(
                    "CREATE TABLE courier_cod_remittance_legacy_auto_verify_setting (
                        business_unit_id INT UNSIGNED PRIMARY KEY,
                        auto_verify_cod_remittance TINYINT(1) NOT NULL,
                        archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        CONSTRAINT chk_cod_legacy_av_bool CHECK (auto_verify_cod_remittance IN (0, 1)),
                        CONSTRAINT fk_cod_legacy_av_bu FOREIGN KEY (business_unit_id) REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
                );
            }
            $pdo->exec('DELETE FROM courier_cod_remittance_legacy_auto_verify_setting');
            $pdo->exec("INSERT INTO courier_cod_remittance_legacy_auto_verify_setting SELECT * FROM `{$bakTable}`");
            $pdo->exec("DROP TABLE IF EXISTS `{$bakTable}`");
            $dropPreflightRoutines($pdo);

            $issues = $post045SchemaIssues($pdo);
            $actualAv = $snapshotFullAvArchive($pdo);
            $actualBs = $snapshotAllBusinessSettings($pdo);
            if ($issues !== [] || $actualAv !== $expectedAv || $actualBs !== $expectedBs) {
                throw new RuntimeException(
                    "Exact auto_verify archive restoration mismatch after {$label}: schema="
                    . json_encode($issues)
                    . ' avMatch=' . (int)($actualAv === $expectedAv)
                    . ' bsMatch=' . (int)($actualBs === $expectedBs)
                );
            }
        } catch (Throwable $e) {
            $cleanupFailed = true;
            throw $e;
        }
    };

    $restoreExactLegacyArchive = static function (
        PDO $pdo,
        string $bakTable,
        array $expectedLeg,
        array $expectedHdrs,
        string $label
    ) use (
        $hasTable,
        $dropPreflightRoutines,
        $post045SchemaIssues,
        $snapshotFullLegacyArchive,
        $snapshotAllRemittanceHeaders,
        &$cleanupFailed
    ): void {
        try {
            if (!$hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')) {
                $pdo->exec(
                    "CREATE TABLE courier_cod_remittance_legacy_lifecycle (
                        allocation_id BIGINT UNSIGNED PRIMARY KEY,
                        remittance_id BIGINT UNSIGNED NOT NULL,
                        business_unit_id INT UNSIGNED NOT NULL,
                        legacy_batch_status ENUM('submitted','completed','verified','discrepancy','cancelled') NOT NULL,
                        legacy_handover_status ENUM('submitted','completed') NOT NULL,
                        legacy_completed_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                        legacy_completed_at DATETIME NULL DEFAULT NULL,
                        legacy_verification_status ENUM('pending','verified') NOT NULL,
                        legacy_verified_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                        legacy_verified_at DATETIME NULL DEFAULT NULL,
                        legacy_verification_mode ENUM('manual','auto_setting','manager_collection') NULL DEFAULT NULL,
                        is_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                        archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_cod_legacy_remit (remittance_id, is_historically_closed),
                        INDEX idx_cod_legacy_bu (business_unit_id),
                        INDEX idx_cod_legacy_completed_emp (legacy_completed_by_employee_id),
                        INDEX idx_cod_legacy_verified_emp (legacy_verified_by_employee_id),
                        CONSTRAINT chk_cod_legacy_closed_bool CHECK (is_historically_closed IN (0, 1)),
                        CONSTRAINT fk_cod_legacy_alloc FOREIGN KEY (allocation_id) REFERENCES courier_cod_remittance_allocation (allocation_id) ON DELETE RESTRICT,
                        CONSTRAINT fk_cod_legacy_remit FOREIGN KEY (remittance_id) REFERENCES courier_cod_remittance (remittance_id) ON DELETE RESTRICT,
                        CONSTRAINT fk_cod_legacy_bu FOREIGN KEY (business_unit_id) REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT,
                        CONSTRAINT fk_cod_legacy_completed_emp FOREIGN KEY (legacy_completed_by_employee_id) REFERENCES employee (employee_id) ON DELETE RESTRICT,
                        CONSTRAINT fk_cod_legacy_verified_emp FOREIGN KEY (legacy_verified_by_employee_id) REFERENCES employee (employee_id) ON DELETE RESTRICT
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
                );
            }
            $pdo->exec('DELETE FROM courier_cod_remittance_legacy_lifecycle');
            $pdo->exec("INSERT INTO courier_cod_remittance_legacy_lifecycle SELECT * FROM `{$bakTable}`");
            $pdo->exec("DROP TABLE IF EXISTS `{$bakTable}`");
            $dropPreflightRoutines($pdo);

            $issues = $post045SchemaIssues($pdo);
            $actualLeg = $snapshotFullLegacyArchive($pdo);
            $actualHdrs = $snapshotAllRemittanceHeaders($pdo);
            if ($issues !== [] || $actualLeg !== $expectedLeg || $actualHdrs !== $expectedHdrs) {
                throw new RuntimeException(
                    "Exact legacy lifecycle archive restoration mismatch after {$label}: schema="
                    . json_encode($issues)
                    . ' legMatch=' . (int)($actualLeg === $expectedLeg)
                    . ' hdrMatch=' . (int)($actualHdrs === $expectedHdrs)
                );
            }
        } catch (Throwable $e) {
            $cleanupFailed = true;
            throw $e;
        }
    };

    // 5a. Drop legacy lifecycle archive while 0/7 legacy columns exist -> BOTH UP and DOWN MUST fail closed
    $origLeg5a = $snapshotFullLegacyArchive($pdo);
    $origHdrs5a = $snapshotAllRemittanceHeaders($pdo);
    $pdo->exec("DROP TABLE IF EXISTS `{$tmpArchBak}`");
    $pdo->exec("CREATE TABLE `{$tmpArchBak}` AS SELECT * FROM courier_cod_remittance_legacy_lifecycle");
    try {
        $pdo->exec('DROP TABLE courier_cod_remittance_legacy_lifecycle');
        $snapBefore5aUp = $capturePost045DataSnapshot($pdo);
        $resMissingArch = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'legacy allocation columns absent/partial without legacy lifecycle archive'
        );
        $snapAfter5aUp = $capturePost045DataSnapshot($pdo);
        check(
            'Up migration 045 rejects 0/7 legacy columns when legacy lifecycle archive table is missing (zero schema or data mutations)',
            $resMissingArch['rejected']
                && !$hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')
                && $countLegacyAllocCols($pdo) === 0
                && !$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
                && $hasTable($pdo, 'courier_cod_remittance_receipt_event')
                && $hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
                && $snapAfter5aUp === $snapBefore5aUp,
            'state=' . $resMissingArch['state'] . ' msg=' . $resMissingArch['message'] . ' recreated=' . (int)$hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')
        );

        $snapBefore5aDown = $capturePost045DataSnapshot($pdo);
        $resDownMissingLegArch = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migDown): void {
                $runSqlFile($pdo, $migDown);
            },
            'legacy lifecycle archive table missing'
        );
        $snapAfter5aDown = $capturePost045DataSnapshot($pdo);
        check(
            'Down migration 045 refuses rollback when legacy columns are absent and lifecycle archive table is missing (zero schema or data mutations)',
            $resDownMissingLegArch['rejected']
                && !$hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')
                && $countLegacyAllocCols($pdo) === 0
                && !$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
                && !$hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')
                && $hasTable($pdo, 'courier_cod_remittance_receipt_event')
                && $hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
                && $snapAfter5aDown === $snapBefore5aDown,
            'state=' . $resDownMissingLegArch['state'] . ' msg=' . $resDownMissingLegArch['message']
        );
    } finally {
        $restoreExactLegacyArchive($pdo, $tmpArchBak, $origLeg5a, $origHdrs5a, 'Test 5a');
    }

    // 5b. Drop auto_verify archive while auto_verify_cod_remittance column is absent -> BOTH UP and DOWN MUST fail closed
    $origAv5b = $snapshotFullAvArchive($pdo);
    $origBs5b = $snapshotAllBusinessSettings($pdo);
    $pdo->exec("DROP TABLE IF EXISTS `{$tmpAvBak}`");
    $pdo->exec("CREATE TABLE `{$tmpAvBak}` AS SELECT * FROM courier_cod_remittance_legacy_auto_verify_setting");
    try {
        $pdo->exec('DROP TABLE courier_cod_remittance_legacy_auto_verify_setting');
        $snapBefore5bUp = $capturePost045DataSnapshot($pdo);
        $resMissingAvArch = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'auto_verify_cod_remittance missing without archive table'
        );
        $snapAfter5bUp = $capturePost045DataSnapshot($pdo);
        check(
            'Up migration 045 rejects missing business_settings.auto_verify_cod_remittance when its archive table is missing (zero schema or data mutations)',
            $resMissingAvArch['rejected']
                && !$hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
                && !$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
                && $countLegacyAllocCols($pdo) === 0
                && $hasTable($pdo, 'courier_cod_remittance_receipt_event')
                && $hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')
                && $snapAfter5bUp === $snapBefore5bUp,
            'state=' . $resMissingAvArch['state'] . ' msg=' . $resMissingAvArch['message']
        );

        $snapBefore5bDown = $capturePost045DataSnapshot($pdo);
        $resDownMissingAvArch = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migDown): void {
                $runSqlFile($pdo, $migDown);
            },
            'auto_verify_cod_remittance archive table missing'
        );
        $snapAfter5bDown = $capturePost045DataSnapshot($pdo);
        check(
            'Down migration 045 refuses rollback when auto_verify_cod_remittance is absent and archive table is missing (zero schema or data mutations)',
            $resDownMissingAvArch['rejected']
                && !$hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
                && !$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
                && !$hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')
                && $countLegacyAllocCols($pdo) === 0
                && $hasTable($pdo, 'courier_cod_remittance_receipt_event')
                && $hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')
                && $snapAfter5bDown === $snapBefore5bDown,
            'state=' . $resDownMissingAvArch['state'] . ' msg=' . $resDownMissingAvArch['message']
        );
    } finally {
        $restoreExactAvArchive($pdo, $tmpAvBak, $origAv5b, $origBs5b, 'Test 5b');
    }

    // 5c. Partially populated auto_verify archive (exists, missing an existing business_settings row) -> BOTH UP and DOWN MUST fail closed
    $origAv5c = $snapshotFullAvArchive($pdo);
    $origBs5c = $snapshotAllBusinessSettings($pdo);
    $pdo->exec("DROP TABLE IF EXISTS `{$tmpAvBak}`");
    $pdo->exec("CREATE TABLE `{$tmpAvBak}` AS SELECT * FROM courier_cod_remittance_legacy_auto_verify_setting");
    try {
        $pdo->exec("DELETE FROM courier_cod_remittance_legacy_auto_verify_setting WHERE business_unit_id = {$unitOn}");

        $snapBefore5cUp = $capturePost045DataSnapshot($pdo);
        $resUpIncompAv = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'auto_verify_cod_remittance archive is incomplete'
        );
        $snapAfter5cUp = $capturePost045DataSnapshot($pdo);
        check(
            'Up migration 045 rejects partially populated auto_verify_cod_remittance archive when column is absent (zero schema or data mutations)',
            $resUpIncompAv['rejected']
                && $post045SchemaIssues($pdo) === []
                && $snapAfter5cUp === $snapBefore5cUp,
            'state=' . $resUpIncompAv['state'] . ' msg=' . $resUpIncompAv['message'] . ' issues=' . json_encode($post045SchemaIssues($pdo))
        );

        $snapBefore5cDown = $capturePost045DataSnapshot($pdo);
        $resDownIncompAv = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migDown): void {
                $runSqlFile($pdo, $migDown);
            },
            'auto_verify_cod_remittance archive is incomplete'
        );
        $snapAfter5cDown = $capturePost045DataSnapshot($pdo);
        check(
            'Down migration 045 refuses rollback when auto_verify_cod_remittance archive is partially populated (zero schema or data mutations)',
            $resDownIncompAv['rejected']
                && $post045SchemaIssues($pdo) === []
                && $snapAfter5cDown === $snapBefore5cDown,
            'state=' . $resDownIncompAv['state'] . ' msg=' . $resDownIncompAv['message'] . ' issues=' . json_encode($post045SchemaIssues($pdo))
        );
    } finally {
        $restoreExactAvArchive($pdo, $tmpAvBak, $origAv5c, $origBs5c, 'Test 5c');
    }

    // 5d. Partially populated legacy lifecycle archive (exists, missing a verified batch allocation) -> BOTH UP and DOWN MUST fail closed
    $origLeg5d = $snapshotFullLegacyArchive($pdo);
    $origHdrs5d = $snapshotAllRemittanceHeaders($pdo);
    $pdo->exec("DROP TABLE IF EXISTS `{$tmpArchBak}`");
    $pdo->exec("CREATE TABLE `{$tmpArchBak}` AS SELECT * FROM courier_cod_remittance_legacy_lifecycle");
    try {
        $pdo->exec("DELETE FROM courier_cod_remittance_legacy_lifecycle WHERE allocation_id = {$allocVerManual}");

        $snapBefore5dUp = $capturePost045DataSnapshot($pdo);
        $resUpIncompLeg = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'incomplete or inconsistent'
        );
        $snapAfter5dUp = $capturePost045DataSnapshot($pdo);
        check(
            'Up migration 045 rejects partially populated legacy lifecycle archive when 0/7 legacy columns remain (zero schema or data mutations)',
            $resUpIncompLeg['rejected']
                && $post045SchemaIssues($pdo) === []
                && $snapAfter5dUp === $snapBefore5dUp,
            'state=' . $resUpIncompLeg['state'] . ' msg=' . $resUpIncompLeg['message'] . ' issues=' . json_encode($post045SchemaIssues($pdo))
        );

        $snapBefore5dDown = $capturePost045DataSnapshot($pdo);
        $resDownIncompLeg = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migDown): void {
                $runSqlFile($pdo, $migDown);
            },
            'legacy lifecycle archive is incomplete'
        );
        $snapAfter5dDown = $capturePost045DataSnapshot($pdo);
        check(
            'Down migration 045 refuses rollback when legacy columns are absent and lifecycle archive is partially populated (zero schema or data mutations)',
            $resDownIncompLeg['rejected']
                && $post045SchemaIssues($pdo) === []
                && $snapAfter5dDown === $snapBefore5dDown,
            'state=' . $resDownIncompLeg['state'] . ' msg=' . $resDownIncompLeg['message'] . ' issues=' . json_encode($post045SchemaIssues($pdo))
        );
    } finally {
        $restoreExactLegacyArchive($pdo, $tmpArchBak, $origLeg5d, $origHdrs5d, 'Test 5d');
    }

    // 5e. Empty auto_verify archive (table exists with 0 rows while auto_verify_cod_remittance is absent) -> BOTH UP and DOWN MUST fail closed
    $origAv5e = $snapshotFullAvArchive($pdo);
    $origBs5e = $snapshotAllBusinessSettings($pdo);
    $pdo->exec("DROP TABLE IF EXISTS `{$tmpAvBak}`");
    $pdo->exec("CREATE TABLE `{$tmpAvBak}` AS SELECT * FROM courier_cod_remittance_legacy_auto_verify_setting");
    try {
        $pdo->exec('DELETE FROM courier_cod_remittance_legacy_auto_verify_setting');

        $snapBefore5eUp = $capturePost045DataSnapshot($pdo);
        $resUpEmptyAv = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'auto_verify_cod_remittance archive is incomplete'
        );
        $snapAfter5eUp = $capturePost045DataSnapshot($pdo);
        check(
            'Up migration 045 rejects absent auto_verify_cod_remittance column with an empty archive table (zero schema or data mutations)',
            $resUpEmptyAv['rejected']
                && $post045SchemaIssues($pdo) === []
                && $snapAfter5eUp['av_rows'] === []
                && $snapAfter5eUp === $snapBefore5eUp,
            'state=' . $resUpEmptyAv['state'] . ' msg=' . $resUpEmptyAv['message'] . ' issues=' . json_encode($post045SchemaIssues($pdo))
        );

        $snapBefore5eDown = $capturePost045DataSnapshot($pdo);
        $resDownEmptyAv = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migDown): void {
                $runSqlFile($pdo, $migDown);
            },
            'auto_verify_cod_remittance archive is incomplete'
        );
        $snapAfter5eDown = $capturePost045DataSnapshot($pdo);
        check(
            'Down migration 045 refuses rollback when auto_verify_cod_remittance is absent and archive table is empty (zero schema or data mutations)',
            $resDownEmptyAv['rejected']
                && $post045SchemaIssues($pdo) === []
                && $snapAfter5eDown['av_rows'] === []
                && $snapAfter5eDown === $snapBefore5eDown,
            'state=' . $resDownEmptyAv['state'] . ' msg=' . $resDownEmptyAv['message'] . ' issues=' . json_encode($post045SchemaIssues($pdo))
        );
    } finally {
        $restoreExactAvArchive($pdo, $tmpAvBak, $origAv5e, $origBs5e, 'Test 5e');
    }

    // 5f. Inconsistent archived legacy_batch_status vs current remittance header -> DOWN MUST fail closed
    $origLeg5f = $snapshotFullLegacyArchive($pdo);
    $origHdrs5f = $snapshotAllRemittanceHeaders($pdo);
    $origLegacyBatchStatus5f = (string)$pdo->query(
        "SELECT legacy_batch_status FROM courier_cod_remittance_legacy_lifecycle WHERE allocation_id = {$allocVerManual}"
    )->fetchColumn();
    try {
        $pdo->exec("UPDATE courier_cod_remittance_legacy_lifecycle SET legacy_batch_status = 'completed' WHERE allocation_id = {$allocVerManual}");
        $snapBefore5fDown = $capturePost045DataSnapshot($pdo);
        $resDownHdrMismatch = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migDown): void {
                $runSqlFile($pdo, $migDown);
            },
            'legacy_batch_status is inconsistent with current remittance header'
        );
        $snapAfter5fDown = $capturePost045DataSnapshot($pdo);
        check(
            'Down migration 045 refuses rollback when archived legacy_batch_status disagrees with current remittance header (zero schema or data mutations)',
            $resDownHdrMismatch['rejected']
                && $post045SchemaIssues($pdo) === []
                && $snapAfter5fDown === $snapBefore5fDown,
            'state=' . $resDownHdrMismatch['state'] . ' msg=' . $resDownHdrMismatch['message'] . ' issues=' . json_encode($post045SchemaIssues($pdo))
        );
    } finally {
        try {
            $pdo->prepare(
                'UPDATE courier_cod_remittance_legacy_lifecycle SET legacy_batch_status = ? WHERE allocation_id = ?'
            )->execute([$origLegacyBatchStatus5f, $allocVerManual]);
            $dropPreflightRoutines($pdo);
            if (
                $post045SchemaIssues($pdo) !== []
                || $snapshotFullLegacyArchive($pdo) !== $origLeg5f
                || $snapshotAllRemittanceHeaders($pdo) !== $origHdrs5f
            ) {
                throw new RuntimeException('Exact restoration verification failed after Test 5f.');
            }
        } catch (Throwable $e) {
            $cleanupFailed = true;
            throw $e;
        }
    }

    // 5g. Submitted batch with a non-default allocation ($allocMixedComp in $batchMixed):
    //     deleting its archive row MUST be caught by BOTH UP and DOWN via the independent archival manifest
    //     (while untouched default allocations under submitted batches like $allocDefault / $allocMixedOpen stay excluded)
    $origLeg5g = $snapshotFullLegacyArchive($pdo);
    $origHdrs5g = $snapshotAllRemittanceHeaders($pdo);
    $pdo->exec("DROP TABLE IF EXISTS `{$tmpArchBak}`");
    $pdo->exec("CREATE TABLE `{$tmpArchBak}` AS SELECT * FROM courier_cod_remittance_legacy_lifecycle");
    try {
        $pdo->exec("DELETE FROM courier_cod_remittance_legacy_lifecycle WHERE allocation_id = {$allocMixedComp}");

        $snapBefore5gUp = $capturePost045DataSnapshot($pdo);
        $resUpSubNonDef = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'incomplete or inconsistent'
        );
        $snapAfter5gUp = $capturePost045DataSnapshot($pdo);
        check(
            'Up migration 045 rejects missing archive row for a non-default allocation under a submitted batch via archival manifest (zero schema or data mutations)',
            $resUpSubNonDef['rejected']
                && $post045SchemaIssues($pdo) === []
                && $snapAfter5gUp === $snapBefore5gUp,
            'state=' . $resUpSubNonDef['state'] . ' msg=' . $resUpSubNonDef['message'] . ' issues=' . json_encode($post045SchemaIssues($pdo))
        );

        $snapBefore5gDown = $capturePost045DataSnapshot($pdo);
        $resDownSubNonDef = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migDown): void {
                $runSqlFile($pdo, $migDown);
            },
            'legacy lifecycle archive is incomplete'
        );
        $snapAfter5gDown = $capturePost045DataSnapshot($pdo);
        check(
            'Down migration 045 rejects missing archive row for a non-default allocation under a submitted batch via archival manifest (zero schema or data mutations)',
            $resDownSubNonDef['rejected']
                && $post045SchemaIssues($pdo) === []
                && $snapAfter5gDown === $snapBefore5gDown,
            'state=' . $resDownSubNonDef['state'] . ' msg=' . $resDownSubNonDef['message'] . ' issues=' . json_encode($post045SchemaIssues($pdo))
        );
    } finally {
        $restoreExactLegacyArchive($pdo, $tmpArchBak, $origLeg5g, $origHdrs5g, 'Test 5g');
    }

    // 5h. Missing archival manifest while 0/7 legacy columns remain (unverifiable archive state) -> BOTH UP and DOWN MUST fail closed
    $origMan5h = $snapshotFullLegacyManifest($pdo);
    $origLeg5h = $snapshotFullLegacyArchive($pdo);
    $pdo->exec("DROP TABLE IF EXISTS `{$tmpManBak}`");
    $pdo->exec("CREATE TABLE `{$tmpManBak}` AS SELECT * FROM courier_cod_remittance_legacy_lifecycle_manifest");
    try {
        $pdo->exec('DROP TABLE courier_cod_remittance_legacy_lifecycle_manifest');

        $snapBefore5hUp = $capturePost045DataSnapshot($pdo);
        $resUpMissingMan = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'legacy lifecycle manifest missing'
        );
        $snapAfter5hUp = $capturePost045DataSnapshot($pdo);
        check(
            'Up migration 045 rejects unverifiable archive state when archival manifest table is missing (zero schema or data mutations)',
            $resUpMissingMan['rejected']
                && !$hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle_manifest')
                && $countLegacyAllocCols($pdo) === 0
                && !$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
                && $hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')
                && $hasTable($pdo, 'courier_cod_remittance_receipt_event')
                && $hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
                && $snapAfter5hUp === $snapBefore5hUp,
            'state=' . $resUpMissingMan['state'] . ' msg=' . $resUpMissingMan['message']
        );

        $snapBefore5hDown = $capturePost045DataSnapshot($pdo);
        $resDownMissingMan = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migDown): void {
                $runSqlFile($pdo, $migDown);
            },
            'legacy lifecycle manifest table missing'
        );
        $snapAfter5hDown = $capturePost045DataSnapshot($pdo);
        check(
            'Down migration 045 rejects rollback when archival manifest table is missing while legacy columns are absent (zero schema or data mutations)',
            $resDownMissingMan['rejected']
                && !$hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle_manifest')
                && $countLegacyAllocCols($pdo) === 0
                && !$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
                && $hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')
                && $hasTable($pdo, 'courier_cod_remittance_receipt_event')
                && $hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
                && $snapAfter5hDown === $snapBefore5hDown,
            'state=' . $resDownMissingMan['state'] . ' msg=' . $resDownMissingMan['message']
        );
    } finally {
        $restoreExactLegacyManifest($pdo, $tmpManBak, $origMan5h, $origLeg5h, 'Test 5h');
    }

    // =========================================================================
    // 6. Rollback safeguard: down migration 045 refuses rollback when a receipt event exists
    // =========================================================================
    $origHdrs6 = $snapshotAllRemittanceHeaders($pdo);
    $origEventCnt6 = (int)$pdo->query('SELECT COUNT(*) FROM courier_cod_remittance_receipt_event')->fetchColumn();
    try {
        $pdo->prepare(
            "INSERT INTO courier_cod_remittance_receipt_event
             (allocation_id, remittance_id, business_unit_id, acknowledgment_role, acknowledged_by_employee_id, acknowledged_by_user_account_id, acknowledged_at)
             VALUES (?, ?, ?, 'receptionist', ?, ?, '2026-01-15 12:00:00')"
        )->execute([$allocDefault, $batchDefault, $unitOn, $empRec, $uidRec]);

        $snapBefore6 = $capturePost045DataSnapshot($pdo);
        $resDownBlocked = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migDown): void {
                $runSqlFile($pdo, $migDown);
            },
            'Refusing to drop recorded receipt history'
        );
        $snapAfter6 = $capturePost045DataSnapshot($pdo);
        $stillHasEvent = (int)$pdo->query(
            "SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocDefault}"
        )->fetchColumn();

        check(
            'Down migration 045 refuses rollback when receipt events exist and leaves schema and data completely unmutated',
            $resDownBlocked['rejected']
                && $stillHasEvent === 1
                && $post045SchemaIssues($pdo) === []
                && $snapAfter6 === $snapBefore6,
            'state=' . $resDownBlocked['state'] . ' msg=' . $resDownBlocked['message'] . ' events=' . $stillHasEvent
        );
    } finally {
        try {
            $pdo->exec("DELETE FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocDefault}");
            $dropPreflightRoutines($pdo);
            $restoredEventCnt6 = (int)$pdo->query('SELECT COUNT(*) FROM courier_cod_remittance_receipt_event')->fetchColumn();
            if (
                $restoredEventCnt6 !== $origEventCnt6
                || $snapshotAllRemittanceHeaders($pdo) !== $origHdrs6
                || $post045SchemaIssues($pdo) !== []
            ) {
                throw new RuntimeException('Exact restoration verification failed after Test 6.');
            }
        } catch (Throwable $e) {
            $cleanupFailed = true;
            throw $e;
        }
    }

    // 6b. Rollback safeguard via 'received' batch header alone (zero receipt events)
    $origHdrs6b = $snapshotAllRemittanceHeaders($pdo);
    $origBatchDefaultStatus6b = (string)$pdo->query(
        "SELECT remittance_status FROM courier_cod_remittance WHERE remittance_id = {$batchDefault}"
    )->fetchColumn();
    try {
        $pdo->exec("UPDATE courier_cod_remittance SET remittance_status = 'received' WHERE remittance_id = {$batchDefault}");
        $snapBefore6b = $capturePost045DataSnapshot($pdo);
        $resDownBlockedHdr = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migDown): void {
                $runSqlFile($pdo, $migDown);
            },
            'Refusing to drop recorded receipt history'
        );
        $snapAfter6b = $capturePost045DataSnapshot($pdo);
        $hdrStatusStillReceived = (string)$pdo->query(
            "SELECT remittance_status FROM courier_cod_remittance WHERE remittance_id = {$batchDefault}"
        )->fetchColumn();

        check(
            'Down migration 045 refuses rollback when a received batch header exists without receipt events (zero schema or data mutations)',
            $resDownBlockedHdr['rejected']
                && $snapBefore6b['receipt_events'] === 0
                && $snapAfter6b['receipt_events'] === 0
                && $hdrStatusStillReceived === 'received'
                && $post045SchemaIssues($pdo) === []
                && $snapAfter6b === $snapBefore6b,
            'state=' . $resDownBlockedHdr['state'] . ' msg=' . $resDownBlockedHdr['message'] . ' status=' . $hdrStatusStillReceived
        );
    } finally {
        try {
            $pdo->prepare(
                'UPDATE courier_cod_remittance SET remittance_status = ? WHERE remittance_id = ?'
            )->execute([$origBatchDefaultStatus6b, $batchDefault]);
            $dropPreflightRoutines($pdo);
            if (
                $snapshotAllRemittanceHeaders($pdo) !== $origHdrs6b
                || $post045SchemaIssues($pdo) !== []
            ) {
                throw new RuntimeException('Exact restoration verification failed after Test 6b.');
            }
        } catch (Throwable $e) {
            $cleanupFailed = true;
            throw $e;
        }
    }

    // =========================================================================
    // 7. Run DOWN migration 045 — verify exact restoration of auto_verify + all 7 legacy lifecycle columns
    // =========================================================================
    $runSqlFile($pdo, $migDown);

    $bsStmt = $pdo->prepare(
        'SELECT business_unit_id, auto_verify_cod_remittance
         FROM business_settings
         WHERE business_unit_id IN (?, ?, ?)'
    );
    $bsStmt->execute([$unitOn, $unitOff, $unitNone]);
    $restoredByUnit = [];
    foreach ($bsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $restoredByUnit[(int)$row['business_unit_id']] = (int)$row['auto_verify_cod_remittance'];
    }

    $liveRestored = $fetchLiveAllocMap($pdo, $allocInList);

    check(
        'Down migration 045 recreates auto_verify_cod_remittance + CHECK, restores exact 1 and 0 values (not default 0), invents no row for Unit C, and drops auto_verify archive table',
        $hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
            && $hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')
            && !$hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
            && ($restoredByUnit[$unitOn] ?? null) === 1
            && ($restoredByUnit[$unitOff] ?? null) === 0
            && !array_key_exists($unitNone, $restoredByUnit),
        'restored=' . json_encode($restoredByUnit)
    );

    $downIssues = $pre045SchemaIssues($pdo);
    check(
        'Down migration 045 restores complete pre-045 schema (all 7 columns, CHECKs, FKs, indexes, header ENUM/CHECK) + exact archived lifecycle values onto courier_cod_remittance_allocation and drops legacy lifecycle archive after verification',
        $downIssues === []
            && $assertLiveRestored($liveRestored),
        'issues=' . json_encode($downIssues)
    );

    // =========================================================================
    // 8. Re-run DOWN migration 045 idempotently
    // =========================================================================
    $runSqlFile($pdo, $migDown);

    $bsStmt->execute([$unitOn, $unitOff, $unitNone]);
    $restoredAfterRerun = [];
    foreach ($bsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $restoredAfterRerun[(int)$row['business_unit_id']] = (int)$row['auto_verify_cod_remittance'];
    }
    $liveAfterDownRerun = $fetchLiveAllocMap($pdo, $allocInList);

    check(
        'Re-running down migration 045 is idempotent and does not overwrite restored auto_verify or lifecycle values',
        ($restoredAfterRerun[$unitOn] ?? null) === 1
            && ($restoredAfterRerun[$unitOff] ?? null) === 0
            && !array_key_exists($unitNone, $restoredAfterRerun)
            && $assertLiveRestored($liveAfterDownRerun)
    );

    // =========================================================================
    // 9. Preflight Hardening (Pre-045 partial-column states) & Genuine Interrupted Recovery
    // =========================================================================
    // Helper: immediately assert a rejected preflight UP attempt caused zero unintended schema or data mutations.
    $negativeUpUnmutatedIssues = static function (
        PDO $pdo,
        bool $expectArchiveTable,
        int $expectedArchiveCountForSeeded = -1
    ) use (
        $hasTable,
        $hasColumn,
        $hasCheck,
        $hasForeignKey,
        $hasIndex,
        $getColumnType,
        $countLegacyAllocCols,
        $allocInList
    ): array {
        $issues = [];
        if ($expectArchiveTable !== $hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')) {
            $issues[] = 'archive_table_presence_mismatch';
        }
        if ($expectArchiveTable !== $hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle_manifest')) {
            $issues[] = 'manifest_table_presence_mismatch';
        }
        if ($expectArchiveTable && $expectedArchiveCountForSeeded >= 0) {
            $archCnt = (int)$pdo->query(
                "SELECT COUNT(*) FROM courier_cod_remittance_legacy_lifecycle WHERE allocation_id IN ({$allocInList})"
            )->fetchColumn();
            if ($archCnt !== $expectedArchiveCountForSeeded) {
                $issues[] = "archive_row_count={$archCnt} (expected {$expectedArchiveCountForSeeded})";
            }
        }
        if ($hasTable($pdo, 'courier_cod_remittance_receipt_event')) {
            $issues[] = 'unexpected_table:courier_cod_remittance_receipt_event';
        }
        if ($hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')) {
            $issues[] = 'unexpected_table:courier_cod_remittance_legacy_auto_verify_setting';
        }
        if ($hasIndex($pdo, 'courier_cod_remittance_allocation', 'uk_cod_alloc_id_remit_bu')) {
            $issues[] = 'unexpected_index:uk_cod_alloc_id_remit_bu';
        }
        if ($countLegacyAllocCols($pdo) !== 6) {
            $issues[] = 'legacy_alloc_cols=' . $countLegacyAllocCols($pdo) . ' (expected 6)';
        }
        foreach (['fk_cod_alloc_completed_emp', 'fk_cod_alloc_verified_emp'] as $fk) {
            if (!$hasForeignKey($pdo, 'courier_cod_remittance_allocation', $fk)) {
                $issues[] = "missing_fk:{$fk}";
            }
        }
        foreach (['idx_cod_alloc_completed_emp', 'idx_cod_alloc_verified_emp'] as $idx) {
            if (!$hasIndex($pdo, 'courier_cod_remittance_allocation', $idx)) {
                $issues[] = "missing_index:{$idx}";
            }
        }
        if (!$hasCheck($pdo, 'courier_cod_remittance', 'chk_cod_remit_header_verified_tuple')) {
            $issues[] = 'missing_check:chk_cod_remit_header_verified_tuple';
        }
        if (!$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')) {
            $issues[] = 'missing:business_settings.auto_verify_cod_remittance';
        }
        if (!$hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')) {
            $issues[] = 'missing_check:chk_biz_settings_auto_verify_bool';
        }
        $hdrEnum = $getColumnType($pdo, 'courier_cod_remittance', 'remittance_status');
        if (str_contains($hdrEnum, "'received'")) {
            $issues[] = "unexpected_enum_received:{$hdrEnum}";
        }
        $activeSeeded = (int)$pdo->query(
            "SELECT COUNT(*) FROM courier_cod_remittance_allocation WHERE allocation_id IN ({$allocInList}) AND allocation_status = 'active'"
        )->fetchColumn();
        if ($activeSeeded !== 8) {
            $issues[] = "seeded_active_allocs={$activeSeeded} (expected 8)";
        }
        return $issues;
    };

    // 9a. Partial columns (6/7, missing verification_mode) without archive table -> MUST abort before any DDL
    // Snapshot EVERY row's non-null verification_mode (including pre-existing rows unrelated to synthetic fixtures).
    $savedVerificationModes = [];
    foreach ($pdo->query('SELECT allocation_id, verification_mode FROM courier_cod_remittance_allocation WHERE verification_mode IS NOT NULL ORDER BY allocation_id ASC') as $vmRow) {
        $savedVerificationModes[(int)$vmRow['allocation_id']] = (string)$vmRow['verification_mode'];
    }
    if (!isset($savedVerificationModes[$allocVerManual], $savedVerificationModes[$allocVerAuto], $savedVerificationModes[$allocVerMgrCol])) {
        throw new RuntimeException('Expected synthetic verified allocations to be present in verification_mode snapshot.');
    }

    try {
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_verification_mode_actor');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_verification_tuple');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_handover_tuple');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP COLUMN verification_mode');

        $resPartialNoArch = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'absent/partial without legacy lifecycle archive'
        );

        $issuesAfter9a = $negativeUpUnmutatedIssues($pdo, false);
        check(
            'Up migration 045 rejects partial legacy columns (6/7) without archive table and leaves schema and seeded rows completely unmutated',
            $resPartialNoArch['rejected'] && $issuesAfter9a === [],
            'state=' . $resPartialNoArch['state'] . ' msg=' . $resPartialNoArch['message'] . ' issues=' . json_encode($issuesAfter9a)
        );

        // 9b. Same partial columns (6/7) WITH an empty/incomplete archive + manifest table -> MUST fail closed
        $pdo->exec(
            "CREATE TABLE courier_cod_remittance_legacy_lifecycle (
                allocation_id BIGINT UNSIGNED PRIMARY KEY,
                remittance_id BIGINT UNSIGNED NOT NULL,
                business_unit_id INT UNSIGNED NOT NULL,
                legacy_batch_status ENUM('submitted','completed','verified','discrepancy','cancelled') NOT NULL,
                legacy_handover_status ENUM('submitted','completed') NOT NULL,
                legacy_completed_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                legacy_completed_at DATETIME NULL DEFAULT NULL,
                legacy_verification_status ENUM('pending','verified') NOT NULL,
                legacy_verified_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                legacy_verified_at DATETIME NULL DEFAULT NULL,
                legacy_verification_mode ENUM('manual','auto_setting','manager_collection') NULL DEFAULT NULL,
                is_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
        $pdo->exec(
            "CREATE TABLE courier_cod_remittance_legacy_lifecycle_manifest (
                allocation_id BIGINT UNSIGNED PRIMARY KEY,
                remittance_id BIGINT UNSIGNED NOT NULL,
                business_unit_id INT UNSIGNED NOT NULL,
                expected_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );

        $resPartialEmptyArch = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'incomplete or inconsistent'
        );

        $issuesAfter9b = $negativeUpUnmutatedIssues($pdo, true, 0);
        check(
            'Up migration 045 rejects partial legacy columns (6/7) with empty archive and causes zero further schema or archive/data mutations',
            $resPartialEmptyArch['rejected'] && $issuesAfter9b === [],
            'state=' . $resPartialEmptyArch['state'] . ' msg=' . $resPartialEmptyArch['message'] . ' issues=' . json_encode($issuesAfter9b)
        );
    } finally {
        // Restore ALL allocations' verification_mode and complete pre-045 baseline before proceeding
        $pdo->exec('DROP TABLE IF EXISTS courier_cod_remittance_legacy_lifecycle_manifest');
        $pdo->exec('DROP TABLE IF EXISTS courier_cod_remittance_legacy_lifecycle');
        $dropPreflightRoutines($pdo);
        if (!$hasColumn($pdo, 'courier_cod_remittance_allocation', 'verification_mode')) {
            $pdo->exec("ALTER TABLE courier_cod_remittance_allocation ADD COLUMN verification_mode ENUM('manual','auto_setting','manager_collection') NULL DEFAULT NULL AFTER verified_at");
        }
        $updVm = $pdo->prepare('UPDATE courier_cod_remittance_allocation SET verification_mode = ? WHERE allocation_id = ?');
        foreach ($savedVerificationModes as $snapAllocId => $snapMode) {
            $updVm->execute([$snapMode, $snapAllocId]);
        }
        $unrestoredVerifiedCnt = (int)$pdo->query(
            "SELECT COUNT(*) FROM courier_cod_remittance_allocation WHERE verification_status = 'verified' AND verification_mode IS NULL"
        )->fetchColumn();
        if ($unrestoredVerifiedCnt > 0) {
            throw new RuntimeException("Test 9a/9b cleanup failed: {$unrestoredVerifiedCnt} verified allocation row(s) still have NULL verification_mode before rollback.");
        }
        $runSqlFile($pdo, $migDown);
        $dropPreflightRoutines($pdo);
        $issues9ab = $pre045SchemaIssues($pdo);
        $liveAfter9ab = $fetchLiveAllocMap($pdo, $allocInList);
        check(
            'Test 9a/9b cleanup restores complete pre-045 schema baseline and all seeded/pre-existing verification modes',
            $issues9ab === [] && $countPreflightRoutines($pdo) === 0 && $assertLiveRestored($liveAfter9ab),
            'issues=' . json_encode($issues9ab)
        );
        if ($issues9ab !== []) {
            throw new RuntimeException('Test 9a/9b cleanup failed schema verification: ' . implode('; ', $issues9ab));
        }
    }

    // 9c. Non-monotonic partial columns (handover_status dropped while verification_mode exists, even with archive) -> MUST fail closed
    try {
        $pdo->exec(
            "CREATE TABLE courier_cod_remittance_legacy_lifecycle (
                allocation_id BIGINT UNSIGNED PRIMARY KEY,
                remittance_id BIGINT UNSIGNED NOT NULL,
                business_unit_id INT UNSIGNED NOT NULL,
                legacy_batch_status ENUM('submitted','completed','verified','discrepancy','cancelled') NOT NULL,
                legacy_handover_status ENUM('submitted','completed') NOT NULL,
                legacy_completed_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                legacy_completed_at DATETIME NULL DEFAULT NULL,
                legacy_verification_status ENUM('pending','verified') NOT NULL,
                legacy_verified_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                legacy_verified_at DATETIME NULL DEFAULT NULL,
                legacy_verification_mode ENUM('manual','auto_setting','manager_collection') NULL DEFAULT NULL,
                is_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
        $pdo->exec(
            "INSERT INTO courier_cod_remittance_legacy_lifecycle
             (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
              legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
              legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
              legacy_verification_mode, is_historically_closed)
             SELECT a.allocation_id, a.remittance_id, a.business_unit_id, r.remittance_status,
                    a.handover_status, a.completed_by_employee_id, a.completed_at,
                    a.verification_status, a.verified_by_employee_id, a.verified_at,
                    a.verification_mode,
                    IF(a.verification_status = 'verified' OR r.remittance_status = 'verified', 1, 0)
             FROM courier_cod_remittance_allocation a
             JOIN courier_cod_remittance r ON r.remittance_id = a.remittance_id
             WHERE a.handover_status <> 'submitted'
                OR a.verification_status <> 'pending'
                OR a.completed_by_employee_id IS NOT NULL
                OR a.completed_at IS NOT NULL
                OR a.verified_by_employee_id IS NOT NULL
                OR a.verified_at IS NOT NULL
                OR a.verification_mode IS NOT NULL
                OR r.remittance_status IN ('completed', 'verified', 'discrepancy')"
        );
        $pdo->exec(
            "CREATE TABLE courier_cod_remittance_legacy_lifecycle_manifest (
                allocation_id BIGINT UNSIGNED PRIMARY KEY,
                remittance_id BIGINT UNSIGNED NOT NULL,
                business_unit_id INT UNSIGNED NOT NULL,
                expected_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
        $pdo->exec(
            "INSERT INTO courier_cod_remittance_legacy_lifecycle_manifest
             (allocation_id, remittance_id, business_unit_id, expected_historically_closed)
             SELECT allocation_id, remittance_id, business_unit_id, is_historically_closed
             FROM courier_cod_remittance_legacy_lifecycle"
        );

        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_verification_mode_actor');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_verification_tuple');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_handover_tuple');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP INDEX idx_cod_alloc_remit_lifecycle');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP COLUMN handover_status');

        $resNonMono = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'non-monotonic partial legacy allocation columns'
        );

        $issuesAfter9c = $negativeUpUnmutatedIssues($pdo, true, 6);
        $archAfter9c = $fetchArchiveMap($pdo, $allocInList);
        $vmPresentAfter9c = $hasColumn($pdo, 'courier_cod_remittance_allocation', 'verification_mode');
        check(
            'Up migration 045 rejects non-monotonic partial legacy columns (handover_status missing while verification_mode present) with zero unintended DDL or archive/data mutations',
            $resNonMono['rejected']
                && $vmPresentAfter9c
                && $issuesAfter9c === []
                && $assertArchiveMatches($archAfter9c),
            'state=' . $resNonMono['state'] . ' msg=' . $resNonMono['message'] . ' issues=' . json_encode($issuesAfter9c)
        );
    } finally {
        // down/045 restores handover_status from courier_cod_remittance_legacy_lifecycle, re-adds index & CHECKs, and drops archive
        $dropPreflightRoutines($pdo);
        $runSqlFile($pdo, $migDown);
        $dropPreflightRoutines($pdo);
        $issues9c = $pre045SchemaIssues($pdo);
        $liveAfter9c = $fetchLiveAllocMap($pdo, $allocInList);
        check(
            'Test 9c rollback restores complete pre-045 schema (7 columns, CHECKs, FKs, indexes, header ENUM/CHECK, no 045 tables) and exact lifecycle data',
            $issues9c === [] && $countPreflightRoutines($pdo) === 0 && $assertLiveRestored($liveAfter9c),
            'issues=' . json_encode($issues9c)
        );
        if ($issues9c !== []) {
            throw new RuntimeException('Test 9c cleanup failed schema verification: ' . implode('; ', $issues9c));
        }
    }

    // 9d. Genuine interrupted Step 3 recovery: complete archive + monotonic 5/7 prefix (verification_mode & verified_at dropped) -> UP MUST succeed!
    try {
        $pdo->exec(
            "CREATE TABLE courier_cod_remittance_legacy_lifecycle (
                allocation_id BIGINT UNSIGNED PRIMARY KEY,
                remittance_id BIGINT UNSIGNED NOT NULL,
                business_unit_id INT UNSIGNED NOT NULL,
                legacy_batch_status ENUM('submitted','completed','verified','discrepancy','cancelled') NOT NULL,
                legacy_handover_status ENUM('submitted','completed') NOT NULL,
                legacy_completed_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                legacy_completed_at DATETIME NULL DEFAULT NULL,
                legacy_verification_status ENUM('pending','verified') NOT NULL,
                legacy_verified_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                legacy_verified_at DATETIME NULL DEFAULT NULL,
                legacy_verification_mode ENUM('manual','auto_setting','manager_collection') NULL DEFAULT NULL,
                is_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
        $pdo->exec(
            "INSERT INTO courier_cod_remittance_legacy_lifecycle
             (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
              legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
              legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
              legacy_verification_mode, is_historically_closed)
             SELECT a.allocation_id, a.remittance_id, a.business_unit_id, r.remittance_status,
                    a.handover_status, a.completed_by_employee_id, a.completed_at,
                    a.verification_status, a.verified_by_employee_id, a.verified_at,
                    a.verification_mode,
                    IF(a.verification_status = 'verified' OR r.remittance_status = 'verified', 1, 0)
             FROM courier_cod_remittance_allocation a
             JOIN courier_cod_remittance r ON r.remittance_id = a.remittance_id
             WHERE a.handover_status <> 'submitted'
                OR a.verification_status <> 'pending'
                OR a.completed_by_employee_id IS NOT NULL
                OR a.completed_at IS NOT NULL
                OR a.verified_by_employee_id IS NOT NULL
                OR a.verified_at IS NOT NULL
                OR a.verification_mode IS NOT NULL
                OR r.remittance_status IN ('completed', 'verified', 'discrepancy')"
        );
        $pdo->exec(
            "CREATE TABLE courier_cod_remittance_legacy_lifecycle_manifest (
                allocation_id BIGINT UNSIGNED PRIMARY KEY,
                remittance_id BIGINT UNSIGNED NOT NULL,
                business_unit_id INT UNSIGNED NOT NULL,
                expected_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
        $pdo->exec(
            "INSERT INTO courier_cod_remittance_legacy_lifecycle_manifest
             (allocation_id, remittance_id, business_unit_id, expected_historically_closed)
             SELECT allocation_id, remittance_id, business_unit_id, is_historically_closed
             FROM courier_cod_remittance_legacy_lifecycle"
        );

        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_verification_mode_actor');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_verification_tuple');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_handover_tuple');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP COLUMN verification_mode');
        $pdo->exec('ALTER TABLE courier_cod_remittance_allocation DROP COLUMN verified_at');

        $runSqlFile($pdo, $migUp);

        $archAfterRecovery = $fetchArchiveMap($pdo, $allocInList);
        $eventsAfterRecovery = (int)$pdo->query(
            "SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id IN ({$allocInList})"
        )->fetchColumn();

        check(
            'Up migration 045 safely recovers a genuine interrupted execution (complete archive + monotonic 5/7 prefix) and completes cleanly',
            $countLegacyAllocCols($pdo) === 0
                && $hasTable($pdo, 'courier_cod_remittance_receipt_event')
                && !$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
                && $eventsAfterRecovery === 0
                && $assertArchiveMatches($archAfterRecovery),
            'cols=' . $countLegacyAllocCols($pdo) . ' events=' . $eventsAfterRecovery
        );
    } finally {
        // Roll back to clean pre-045 state so final state matches expectations
        $dropPreflightRoutines($pdo);
        $runSqlFile($pdo, $migDown);
        $dropPreflightRoutines($pdo);
    }

    $liveAfterRecoveryDown = $fetchLiveAllocMap($pdo, $allocInList);
    $issues9d = $pre045SchemaIssues($pdo);
    check(
        'Down migration 045 after interrupted-run recovery restores exact pre-045 lifecycle state and complete schema (CHECKs, FKs, indexes, header ENUM/CHECK, no 045 tables) with zero partial mutation',
        $issues9d === []
            && $countPreflightRoutines($pdo) === 0
            && $assertLiveRestored($liveAfterRecoveryDown),
        'issues=' . json_encode($issues9d)
    );

    // 9e. All 7 legacy columns present (@c045_legacy_col_cnt = 7) with pre-existing inconsistent archive/manifest
    //     (extra manifest row for untouched default allocation + mismatched expected_historically_closed) -> UP MUST fail closed with zero schema or data mutations
    try {
        $pdo->exec(
            "CREATE TABLE courier_cod_remittance_legacy_lifecycle (
                allocation_id BIGINT UNSIGNED PRIMARY KEY,
                remittance_id BIGINT UNSIGNED NOT NULL,
                business_unit_id INT UNSIGNED NOT NULL,
                legacy_batch_status ENUM('submitted','completed','verified','discrepancy','cancelled') NOT NULL,
                legacy_handover_status ENUM('submitted','completed') NOT NULL,
                legacy_completed_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                legacy_completed_at DATETIME NULL DEFAULT NULL,
                legacy_verification_status ENUM('pending','verified') NOT NULL,
                legacy_verified_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                legacy_verified_at DATETIME NULL DEFAULT NULL,
                legacy_verification_mode ENUM('manual','auto_setting','manager_collection') NULL DEFAULT NULL,
                is_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
        $pdo->exec(
            "INSERT INTO courier_cod_remittance_legacy_lifecycle
             (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
              legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
              legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
              legacy_verification_mode, is_historically_closed)
             SELECT a.allocation_id, a.remittance_id, a.business_unit_id, r.remittance_status,
                    a.handover_status, a.completed_by_employee_id, a.completed_at,
                    a.verification_status, a.verified_by_employee_id, a.verified_at,
                    a.verification_mode,
                    IF(a.verification_status = 'verified' OR r.remittance_status = 'verified', 1, 0)
             FROM courier_cod_remittance_allocation a
             JOIN courier_cod_remittance r ON r.remittance_id = a.remittance_id
             WHERE a.handover_status <> 'submitted'
                OR a.verification_status <> 'pending'
                OR a.completed_by_employee_id IS NOT NULL
                OR a.completed_at IS NOT NULL
                OR a.verified_by_employee_id IS NOT NULL
                OR a.verified_at IS NOT NULL
                OR a.verification_mode IS NOT NULL
                OR r.remittance_status IN ('completed', 'verified', 'discrepancy')"
        );
        $pdo->exec(
            "CREATE TABLE courier_cod_remittance_legacy_lifecycle_manifest (
                allocation_id BIGINT UNSIGNED PRIMARY KEY,
                remittance_id BIGINT UNSIGNED NOT NULL,
                business_unit_id INT UNSIGNED NOT NULL,
                expected_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
        $pdo->exec(
            "INSERT INTO courier_cod_remittance_legacy_lifecycle_manifest
             (allocation_id, remittance_id, business_unit_id, expected_historically_closed)
             SELECT allocation_id, remittance_id, business_unit_id, is_historically_closed
             FROM courier_cod_remittance_legacy_lifecycle"
        );
        // Inject an extra manifest row (untouched default allocation) and a mismatched closure flag
        $pdo->prepare(
            'INSERT INTO courier_cod_remittance_legacy_lifecycle_manifest
             (allocation_id, remittance_id, business_unit_id, expected_historically_closed)
             VALUES (?, ?, ?, 0)'
        )->execute([$allocDefault, $batchDefault, $unitOn]);
        $pdo->exec(
            "UPDATE courier_cod_remittance_legacy_lifecycle_manifest
             SET expected_historically_closed = 0
             WHERE allocation_id = {$allocVerManual}"
        );

        $liveBefore9e = $fetchLiveAllocMap($pdo, $allocInList);
        $archBefore9e = $snapshotFullLegacyArchive($pdo);
        $manBefore9e = $snapshotFullLegacyManifest($pdo);
        $bsBefore9e = $snapshotAllBusinessSettings($pdo);
        $hdrBefore9e = $snapshotAllRemittanceHeaders($pdo);

        $resPreDropManMismatch = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'incomplete or inconsistent'
        );

        $liveAfter9e = $fetchLiveAllocMap($pdo, $allocInList);
        $archAfter9e = $snapshotFullLegacyArchive($pdo);
        $manAfter9e = $snapshotFullLegacyManifest($pdo);
        $bsAfter9e = $snapshotAllBusinessSettings($pdo);
        $hdrAfter9e = $snapshotAllRemittanceHeaders($pdo);
        $hdrEnumAfter9e = $getColumnType($pdo, 'courier_cod_remittance', 'remittance_status');

        check(
            'Up migration 045 rejects inconsistent/extra pre-existing archive and manifest rows when all 7 legacy columns are present (zero schema or data mutations)',
            $resPreDropManMismatch['rejected']
                && $countLegacyAllocCols($pdo) === 7
                && $hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
                && $hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')
                && $hasCheck($pdo, 'courier_cod_remittance_allocation', 'chk_cod_alloc_handover_tuple')
                && $hasCheck($pdo, 'courier_cod_remittance_allocation', 'chk_cod_alloc_verification_tuple')
                && $hasCheck($pdo, 'courier_cod_remittance_allocation', 'chk_cod_alloc_verification_mode_actor')
                && !$hasTable($pdo, 'courier_cod_remittance_receipt_event')
                && !$hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
                && !$hasIndex($pdo, 'courier_cod_remittance_allocation', 'uk_cod_alloc_id_remit_bu')
                && !str_contains($hdrEnumAfter9e, "'received'")
                && $liveAfter9e === $liveBefore9e
                && $archAfter9e === $archBefore9e
                && $manAfter9e === $manBefore9e
                && $bsAfter9e === $bsBefore9e
                && $hdrAfter9e === $hdrBefore9e,
            'state=' . $resPreDropManMismatch['state'] . ' msg=' . $resPreDropManMismatch['message']
        );
    } finally {
        try {
            $pdo->exec('DROP TABLE IF EXISTS courier_cod_remittance_legacy_lifecycle_manifest');
            $pdo->exec('DROP TABLE IF EXISTS courier_cod_remittance_legacy_lifecycle');
            $dropPreflightRoutines($pdo);
            $issues9e = $pre045SchemaIssues($pdo);
            if ($issues9e !== []) {
                throw new RuntimeException('Test 9e cleanup failed schema verification: ' . implode('; ', $issues9e));
            }
        } catch (Throwable $e) {
            $cleanupFailed = true;
            throw $e;
        }
    }

    // 9f. Only the legacy lifecycle archive table exists before UP runs (@c045_legacy_col_cnt = 7, no manifest table yet)
    //     and contains an extra row for an untouched default allocation ($allocDefault) ->
    //     Step 1 pre-drop bidirectional manifest validation MUST reject before dropping any legacy columns,
    //     leaving all live tables, constraints, indexes, and live data completely unchanged.
    try {
        $pdo->exec(
            "CREATE TABLE courier_cod_remittance_legacy_lifecycle (
                allocation_id BIGINT UNSIGNED PRIMARY KEY,
                remittance_id BIGINT UNSIGNED NOT NULL,
                business_unit_id INT UNSIGNED NOT NULL,
                legacy_batch_status ENUM('submitted','completed','verified','discrepancy','cancelled') NOT NULL,
                legacy_handover_status ENUM('submitted','completed') NOT NULL,
                legacy_completed_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                legacy_completed_at DATETIME NULL DEFAULT NULL,
                legacy_verification_status ENUM('pending','verified') NOT NULL,
                legacy_verified_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
                legacy_verified_at DATETIME NULL DEFAULT NULL,
                legacy_verification_mode ENUM('manual','auto_setting','manager_collection') NULL DEFAULT NULL,
                is_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
                archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
        // Insert an extra archive row for the untouched default allocation ($allocDefault), which Step 1's manifest will not include
        $pdo->prepare(
            "INSERT INTO courier_cod_remittance_legacy_lifecycle
             (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
              legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
              legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
              legacy_verification_mode, is_historically_closed)
             VALUES (?, ?, ?, 'submitted', 'submitted', NULL, NULL, 'pending', NULL, NULL, NULL, 0)"
        )->execute([$allocDefault, $batchDefault, $unitOn]);

        $liveBefore9f = $fetchLiveAllocMap($pdo, $allocInList);
        $bsBefore9f = $snapshotAllBusinessSettings($pdo);
        $hdrBefore9f = $snapshotAllRemittanceHeaders($pdo);

        $resPreDropExtraArch = $expectSqlState45000(
            static function () use ($runSqlFile, $pdo, $migUp): void {
                $runSqlFile($pdo, $migUp);
            },
            'mismatched or extra rows before column drop'
        );

        $liveAfter9f = $fetchLiveAllocMap($pdo, $allocInList);
        $bsAfter9f = $snapshotAllBusinessSettings($pdo);
        $hdrAfter9f = $snapshotAllRemittanceHeaders($pdo);
        $hdrEnumAfter9f = $getColumnType($pdo, 'courier_cod_remittance', 'remittance_status');

        check(
            'Up migration 045 pre-drop manifest check rejects an extra row when only the legacy archive table pre-exists (zero live schema or data changes)',
            $resPreDropExtraArch['rejected']
                && $countLegacyAllocCols($pdo) === 7
                && $hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
                && $hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')
                && $hasCheck($pdo, 'courier_cod_remittance_allocation', 'chk_cod_alloc_handover_tuple')
                && $hasCheck($pdo, 'courier_cod_remittance_allocation', 'chk_cod_alloc_verification_tuple')
                && $hasCheck($pdo, 'courier_cod_remittance_allocation', 'chk_cod_alloc_verification_mode_actor')
                && $hasForeignKey($pdo, 'courier_cod_remittance_allocation', 'fk_cod_alloc_completed_emp')
                && $hasForeignKey($pdo, 'courier_cod_remittance_allocation', 'fk_cod_alloc_verified_emp')
                && $hasIndex($pdo, 'courier_cod_remittance_allocation', 'idx_cod_alloc_remit_lifecycle')
                && $hasIndex($pdo, 'courier_cod_remittance_allocation', 'idx_cod_alloc_completed_emp')
                && $hasIndex($pdo, 'courier_cod_remittance_allocation', 'idx_cod_alloc_verified_emp')
                && !$hasIndex($pdo, 'courier_cod_remittance_allocation', 'uk_cod_alloc_id_remit_bu')
                && !$hasTable($pdo, 'courier_cod_remittance_receipt_event')
                && !$hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
                && $hasCheck($pdo, 'courier_cod_remittance', 'chk_cod_remit_header_verified_tuple')
                && !str_contains($hdrEnumAfter9f, "'received'")
                && $liveAfter9f === $liveBefore9f
                && $bsAfter9f === $bsBefore9f
                && $hdrAfter9f === $hdrBefore9f,
            'state=' . $resPreDropExtraArch['state'] . ' msg=' . $resPreDropExtraArch['message']
        );
    } finally {
        try {
            $pdo->exec('DROP TABLE IF EXISTS courier_cod_remittance_legacy_lifecycle_manifest');
            $pdo->exec('DROP TABLE IF EXISTS courier_cod_remittance_legacy_lifecycle');
            $dropPreflightRoutines($pdo);
            $issues9f = $pre045SchemaIssues($pdo);
            if ($issues9f !== []) {
                throw new RuntimeException('Test 9f cleanup failed schema verification: ' . implode('; ', $issues9f));
            }
        } catch (Throwable $e) {
            $cleanupFailed = true;
            throw $e;
        }
    }
} finally {
    try {
        $dropPreflightRoutines($pdo);
        $pdo->exec("DROP TABLE IF EXISTS `{$tmpArchBak}`");
        $pdo->exec("DROP TABLE IF EXISTS `{$tmpAvBak}`");
        $pdo->exec("DROP TABLE IF EXISTS `{$tmpManBak}`");

        if ($cleanupRemittances) {
            $rList = implode(',', array_map('intval', $cleanupRemittances));
            if ($hasTable($pdo, 'courier_cod_remittance_receipt_event')) {
                $pdo->exec("DELETE FROM courier_cod_remittance_receipt_event WHERE remittance_id IN ({$rList})");
            }
            if ($hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle_manifest')) {
                $pdo->exec("DELETE FROM courier_cod_remittance_legacy_lifecycle_manifest WHERE remittance_id IN ({$rList})");
            }
            if ($hasTable($pdo, 'courier_cod_remittance_legacy_lifecycle')) {
                $pdo->exec("DELETE FROM courier_cod_remittance_legacy_lifecycle WHERE remittance_id IN ({$rList})");
            }
            $pdo->exec("DELETE FROM courier_cod_remittance_allocation WHERE remittance_id IN ({$rList})");
            $pdo->exec("DELETE FROM courier_cod_remittance WHERE remittance_id IN ({$rList})");
        }
        if ($cleanupPayments) {
            $pList = implode(',', array_map('intval', $cleanupPayments));
            $pdo->exec("DELETE FROM payment WHERE payment_id IN ({$pList})");
        }
        if ($cleanupOrders) {
            $oList = implode(',', array_map('intval', $cleanupOrders));
            $pdo->exec("DELETE FROM customer_order WHERE order_id IN ({$oList})");
        }
        if ($cleanupEmployees) {
            $eList = implode(',', array_map('intval', $cleanupEmployees));
            $pdo->exec("DELETE FROM employee WHERE employee_id IN ({$eList})");
        }
        if ($cleanupCustomers) {
            $cList = implode(',', array_map('intval', $cleanupCustomers));
            $pdo->exec("DELETE FROM customer WHERE customer_id IN ({$cList})");
        }
        if ($cleanupUsers) {
            $usrList = implode(',', array_map('intval', $cleanupUsers));
            $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$usrList})");
        }
        if ($cleanupBranches) {
            $bList = implode(',', array_map('intval', $cleanupBranches));
            $pdo->exec("DELETE FROM branch WHERE branch_id IN ({$bList})");
        }
        if ($cleanupUnits) {
            $uList = implode(',', array_map('intval', $cleanupUnits));
            if ($hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')) {
                $pdo->exec("DELETE FROM courier_cod_remittance_legacy_auto_verify_setting WHERE business_unit_id IN ({$uList})");
            }
            $pdo->exec("DELETE FROM business_settings WHERE business_unit_id IN ({$uList})");
            $pdo->exec("DELETE FROM business_unit WHERE business_unit_id IN ({$uList})");
        }

        // Restore exact starting schema state using full schema inspection (handles partial states reliably)
        if ($originallyApplied) {
            if ($post045SchemaIssues($pdo) !== []) {
                $dropPreflightRoutines($pdo);
                try {
                    $runSqlFile($pdo, $migUp);
                } catch (Throwable $partialUpErr) {
                    // If a mid-test failure left a partial state UP refuses, normalize via DOWN then re-apply UP
                    $dropPreflightRoutines($pdo);
                    $runSqlFile($pdo, $migDown);
                    $dropPreflightRoutines($pdo);
                    $runSqlFile($pdo, $migUp);
                }
            }
        } else {
            if ($pre045SchemaIssues($pdo) !== []) {
                $dropPreflightRoutines($pdo);
                $runSqlFile($pdo, $migDown);
            }
        }
        $dropPreflightRoutines($pdo);

        // Verify all synthetic records and temporary objects were actually removed
        $residualTargets = [
            ['table' => 'courier_cod_remittance_receipt_event', 'col' => 'remittance_id', 'ids' => $cleanupRemittances, 'optional' => true],
            ['table' => 'courier_cod_remittance_legacy_lifecycle_manifest', 'col' => 'remittance_id', 'ids' => $cleanupRemittances, 'optional' => true],
            ['table' => 'courier_cod_remittance_legacy_lifecycle', 'col' => 'remittance_id', 'ids' => $cleanupRemittances, 'optional' => true],
            ['table' => 'courier_cod_remittance_allocation', 'col' => 'remittance_id', 'ids' => $cleanupRemittances, 'optional' => false],
            ['table' => 'courier_cod_remittance', 'col' => 'remittance_id', 'ids' => $cleanupRemittances, 'optional' => false],
            ['table' => 'payment', 'col' => 'payment_id', 'ids' => $cleanupPayments, 'optional' => false],
            ['table' => 'customer_order', 'col' => 'order_id', 'ids' => $cleanupOrders, 'optional' => false],
            ['table' => 'employee', 'col' => 'employee_id', 'ids' => $cleanupEmployees, 'optional' => false],
            ['table' => 'customer', 'col' => 'customer_id', 'ids' => $cleanupCustomers, 'optional' => false],
            ['table' => 'user_account', 'col' => 'user_account_id', 'ids' => $cleanupUsers, 'optional' => false],
            ['table' => 'branch', 'col' => 'branch_id', 'ids' => $cleanupBranches, 'optional' => false],
            ['table' => 'courier_cod_remittance_legacy_auto_verify_setting', 'col' => 'business_unit_id', 'ids' => $cleanupUnits, 'optional' => true],
            ['table' => 'business_settings', 'col' => 'business_unit_id', 'ids' => $cleanupUnits, 'optional' => false],
            ['table' => 'business_unit', 'col' => 'business_unit_id', 'ids' => $cleanupUnits, 'optional' => false],
        ];
        $leftovers = [];
        foreach ($residualTargets as $t) {
            if (empty($t['ids'])) {
                continue;
            }
            if ($t['optional'] && !$hasTable($pdo, $t['table'])) {
                continue;
            }
            $idList = implode(',', array_map('intval', $t['ids']));
            $rem = (int)$pdo->query("SELECT COUNT(*) FROM `{$t['table']}` WHERE `{$t['col']}` IN ({$idList})")->fetchColumn();
            if ($rem > 0) {
                $leftovers[] = "{$t['table']}={$rem}";
            }
        }
        if ($hasTable($pdo, $tmpArchBak)) {
            $leftovers[] = $tmpArchBak;
        }
        if ($hasTable($pdo, $tmpAvBak)) {
            $leftovers[] = $tmpAvBak;
        }
        if ($hasTable($pdo, $tmpManBak)) {
            $leftovers[] = $tmpManBak;
        }
        $remRoutines = $countPreflightRoutines($pdo);
        if ($remRoutines > 0) {
            $leftovers[] = "preflight_routines={$remRoutines}";
        }
        if ($leftovers !== []) {
            $cleanupFailed = true;
            $failed++;
            fwrite(STDERR, 'FAIL (cleanup): synthetic records or temp objects remain: ' . implode(', ', $leftovers) . "\n");
        }

        // Verify the restored final schema matches the original starting state (pre-045 OR post-045)
        $finalIssues = $originallyApplied ? $post045SchemaIssues($pdo) : $pre045SchemaIssues($pdo);
        if ($finalIssues !== []) {
            $cleanupFailed = true;
            $failed++;
            $modeLabel = $originallyApplied ? 'post-045' : 'pre-045';
            fwrite(
                STDERR,
                "FAIL (cleanup): final {$modeLabel} schema verification failed: " . json_encode($finalIssues) . "\n"
            );
        }

        // Verify pre-existing business_settings (including auto_verify_cod_remittance values) and remittance headers match baseline exactly
        if ($baselineBusinessSettings !== null && $snapshotAllBusinessSettings($pdo) !== $baselineBusinessSettings) {
            $cleanupFailed = true;
            $failed++;
            fwrite(STDERR, "FAIL (cleanup): pre-existing business_settings rows (including auto_verify_cod_remittance) do not match baseline snapshot.\n");
        }
        if (
            $originallyApplied
            && $baselinePost045AvValues !== null
            && (
                !$hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
                || $snapshotAvArchiveValues($pdo) !== $baselinePost045AvValues
            )
        ) {
            $cleanupFailed = true;
            $failed++;
            fwrite(STDERR, "FAIL (cleanup): restored post-045 archived auto_verify_cod_remittance values do not match baseline snapshot.\n");
        }
        if ($baselineRemittanceHeaders !== null && $snapshotAllRemittanceHeaders($pdo) !== $baselineRemittanceHeaders) {
            $cleanupFailed = true;
            $failed++;
            fwrite(STDERR, "FAIL (cleanup): pre-existing courier_cod_remittance header rows do not match baseline snapshot.\n");
        }
    } catch (Throwable $cleanupErr) {
        $cleanupFailed = true;
        $failed++;
        fwrite(STDERR, "FAIL (cleanup): {$cleanupErr->getMessage()}\n");
    }
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit(($failed > 0 || $cleanupFailed) ? 1 : 0);
