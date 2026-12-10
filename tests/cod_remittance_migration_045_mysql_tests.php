<?php
declare(strict_types=1);

/**
 * PawCariño — Migration 045 (COD Remittance Receipt Acknowledgments) MySQL 8.4 Migration Suite
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test_phase2_mysql`
 * or `vetgrpet_test_regression`). Never touches `vetgrpet_db` or `vetgrpet_test`.
 *
 * Verifies:
 *  1. Up migration 045 archives each existing `business_settings.auto_verify_cod_remittance` value
 *     (`1` and `0`) keyed by `business_unit_id` into `courier_cod_remittance_legacy_auto_verify_setting`
 *     BEFORE dropping the column and CHECK constraint.
 *  2. Business units with NO `business_settings` row do NOT receive invented archive rows.
 *  3. Re-running up migration 045 is idempotent and preserves archived `1` and `0` values intact.
 *  4. Down migration 045 recreates `business_settings.auto_verify_cod_remittance` + CHECK constraint,
 *     restores exact archived `1` and `0` values for their respective business units (without replacing
 *     `1` with the column default `0`), does NOT invent a `business_settings` row for units that had
 *     none, and drops `courier_cod_remittance_legacy_auto_verify_setting` only after restoration succeeds.
 *  5. Down migration 045 is safely idempotent on re-run.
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

$migUp = dirname(__DIR__) . '/database/migrations/045_cod_remittance_receipt_acknowledgments.sql';
$migDown = dirname(__DIR__) . '/database/migrations/down/045_cod_remittance_receipt_acknowledgments.down.sql';

$suffix = bin2hex(random_bytes(4));
$originallyApplied = false;
$cleanupUnits = [];

try {
    $originallyApplied = !$hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance');

    // Start from clean pre-045 schema state (requires zero recorded receipt events in disposable DB)
    if ($originallyApplied) {
        $runSqlFile($pdo, $migDown);
    }

    check(
        'Pre-045 baseline has business_settings.auto_verify_cod_remittance and CHECK constraint',
        $hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
            && $hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')
    );

    // Seed 3 synthetic business units:
    //   Unit A -> auto_verify_cod_remittance = 1
    //   Unit B -> auto_verify_cod_remittance = 0
    //   Unit C -> NO business_settings row at all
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

    // 1. Run UP migration 045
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

    // 2. Re-run UP migration 045 idempotently
    $runSqlFile($pdo, $migUp);
    $archStmt->execute([$unitOn, $unitOff, $unitNone]);
    $archivedAfterRerun = [];
    foreach ($archStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $archivedAfterRerun[(int)$row['business_unit_id']] = (int)$row['auto_verify_cod_remittance'];
    }

    check(
        'Re-running up migration 045 is idempotent and preserves archived 1 and 0 values intact',
        ($archivedAfterRerun[$unitOn] ?? null) === 1
            && ($archivedAfterRerun[$unitOff] ?? null) === 0
            && !array_key_exists($unitNone, $archivedAfterRerun)
    );

    // 3. Run DOWN migration 045 -> restores column, CHECK, and exact 1 & 0 values; drops archive table after restoration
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

    check(
        'Down migration 045 recreates auto_verify_cod_remittance + CHECK, restores exact 1 and 0 values (not default 0), invents no row for Unit C, and drops temporary archive table',
        $hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')
            && $hasCheck($pdo, 'business_settings', 'chk_biz_settings_auto_verify_bool')
            && !$hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')
            && ($restoredByUnit[$unitOn] ?? null) === 1
            && ($restoredByUnit[$unitOff] ?? null) === 0
            && !array_key_exists($unitNone, $restoredByUnit),
        'restored=' . json_encode($restoredByUnit)
    );

    // 4. Re-run DOWN migration 045 idempotently -> restored 1 and 0 values remain intact
    $runSqlFile($pdo, $migDown);
    $bsStmt->execute([$unitOn, $unitOff, $unitNone]);
    $restoredAfterRerun = [];
    foreach ($bsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $restoredAfterRerun[(int)$row['business_unit_id']] = (int)$row['auto_verify_cod_remittance'];
    }

    check(
        'Re-running down migration 045 is idempotent and does not overwrite restored 1/0 values',
        ($restoredAfterRerun[$unitOn] ?? null) === 1
            && ($restoredAfterRerun[$unitOff] ?? null) === 0
            && !array_key_exists($unitNone, $restoredAfterRerun)
    );
} finally {
    try {
        if ($cleanupUnits) {
            $uList = implode(',', array_map('intval', $cleanupUnits));
            if ($hasTable($pdo, 'courier_cod_remittance_legacy_auto_verify_setting')) {
                $pdo->exec("DELETE FROM courier_cod_remittance_legacy_auto_verify_setting WHERE business_unit_id IN ({$uList})");
            }
            $pdo->exec("DELETE FROM business_settings WHERE business_unit_id IN ({$uList})");
            $pdo->exec("DELETE FROM business_unit WHERE business_unit_id IN ({$uList})");
        }
        if ($originallyApplied && $hasColumn($pdo, 'business_settings', 'auto_verify_cod_remittance')) {
            $runSqlFile($pdo, $migUp);
        }
    } catch (Throwable $cleanupErr) {
        fwrite(STDERR, "Cleanup warning: {$cleanupErr->getMessage()}\n");
    }
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
