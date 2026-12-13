<?php
declare(strict_types=1);

/**
 * PawCariño — Unit-2 Hybrid Receptionist Billing (Consultation-Referenced Invoice Builder) Verification Suite.
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test`,
 * `vetgrpet_test_phase2_mysql`, or `vetgrpet_test_regression`).
 * Usage: tools\php83\php.exe tests\unit2_hybrid_receptionist_billing_tests.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;
use App\Models\Units;
use App\Services\VetClinicBillingService;
use App\Services\VetClinicDailySummaryService;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedTestDatabases = ['vetgrpet_test', 'vetgrpet_test_phase2_mysql', 'vetgrpet_test_regression'];
if ($dbName === '' || !in_array($dbName, $allowedTestDatabases, true)) {
    fwrite(STDERR, "Refusing to run against non-allowlisted database: {$dbName}\n");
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

$suffix = bin2hex(random_bytes(4));

// =========================================================================
// 1. Schema & Idempotency Verification
// =========================================================================
$iiCols = $pdo->query(
    "SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_item'
       AND COLUMN_NAME IN ('item_type', 'service_id', 'description', 'quantity', 'unit_price', 'line_total', 'performed_service_id')"
)->fetchAll(PDO::FETCH_KEY_PAIR);

check(
    'Schema: invoice_item has all hybrid billing columns and nullable performed_service_id',
    count($iiCols) === 7 && ($iiCols['performed_service_id'] ?? '') === 'YES',
    json_encode($iiCols)
);

$siCols = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_invoice'
       AND COLUMN_NAME IN ('billed_by_employee_id', 'is_waived', 'waiver_reason', 'services_subtotal', 'medications_subtotal', 'total_amount')"
)->fetchAll(PDO::FETCH_COLUMN);

check(
    'Schema: service_invoice has billed_by_employee_id, is_waived, waiver_reason, services_subtotal, medications_subtotal, total_amount',
    count($siCols) === 6,
    'found=' . implode(',', $siCols)
);

// Re-run migration 057 SQL to verify idempotency
$migSql = file_get_contents(dirname(__DIR__) . '/database/migrations/057_unit2_hybrid_receptionist_billing.sql');
$migSql = preg_replace('/^\s*--.*$/m', '', (string)$migSql);
$migStmts = array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", (string)$migSql) . "\n")));
$idempotentOk = true;
$idempotentErr = '';
try {
    foreach ($migStmts as $st) {
        if ($st !== '') {
            $pdo->exec($st);
        }
    }
} catch (Throwable $e) {
    $idempotentOk = false;
    $idempotentErr = $e->getMessage();
}
check('Migration 057 is idempotent on re-execution', $idempotentOk, $idempotentErr);

// =========================================================================
// 2. Seed Isolated Test Fixtures (Unit 2)
// =========================================================================
$branchId = Units::mainBranchId(2);
$confirmedStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1")->fetchColumn();

// Create Receptionist & Veterinarian
$createStaff = static function (PDO $db, string $first, string $last, string $pos) use ($suffix): array {
    $email = strtolower($first . '.' . $last . '.' . $suffix) . '@vetbilltest.local';
    $uname = strtolower($first . '_' . $last . '_' . $suffix);
    $hash = password_hash('TestPass12345!', PASSWORD_DEFAULT);
    $db->prepare(
        "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
         VALUES (?, ?, ?, 'active', 0, NOW())"
    )->execute([$email, $uname, $hash]);
    $uid = (int)$db->lastInsertId();

    $db->prepare(
        "INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status)
         VALUES (?, 2, ?, ?, ?, 'active')"
    )->execute([$uid, $first, $last, $pos]);
    $empId = (int)$db->lastInsertId();

    return ['user_id' => $uid, 'employee_id' => $empId, 'full_name' => "{$first} {$last}"];
};

$recep = $createStaff($pdo, 'Clara', 'Biller' . $suffix, 'Receptionist');
$vet = $createStaff($pdo, 'DrMarco', 'Clinician' . $suffix, 'Lead Veterinarian');

// Create Customer + Pet
$custEmail = "owner.{$suffix}@vetbilltest.local";
$pdo->prepare(
    "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
     VALUES (?, ?, ?, 'active', 0, NOW())"
)->execute([$custEmail, "owner_{$suffix}", password_hash('TestPass12345!', PASSWORD_DEFAULT)]);
$custUid = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, 'Juan', 'DelaCruz', '09171234567', 'active')")
    ->execute([$custUid]);
$customerId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, pet_status) VALUES (?, 'Bantay', 'Dog', 'Aspin', 'active')")
    ->execute([$customerId]);
$petId = (int)$pdo->lastInsertId();

// Create a dedicated active medical service priced at exactly ₱500.00 and an inactive service
$pdo->prepare(
    "INSERT INTO service (service_name, service_category, base_price, estimated_duration_minutes, service_status)
     VALUES (?, 'medical', 500.00, 30, 'active')"
)->execute(["General Vet Consultation {$suffix}"]);
$activeSvcId = (int)$pdo->lastInsertId();

$pdo->prepare(
    "INSERT INTO service (service_name, service_category, base_price, estimated_duration_minutes, service_status)
     VALUES (?, 'medical', 999.00, 30, 'inactive')"
)->execute(["Inactive Vet Service {$suffix}"]);
$inactiveSvcId = (int)$pdo->lastInsertId();

// Create two Unit-2 appointments: Appt A (paid hybrid) & Appt B (waived ₱0.00)
$todayManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');

$createAppt = static function (PDO $db) use ($branchId, $customerId, $petId, $confirmedStatusId, $todayManila): array {
    $db->prepare(
        "INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, preferred_date, preferred_time, notes)
         VALUES (2, ?, ?, ?, 'medical', ?, '10:00:00', '{}')"
    )->execute([$branchId, $customerId, $confirmedStatusId, $todayManila]);
    $apptId = (int)$db->lastInsertId();

    $db->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")
        ->execute([$apptId, $petId]);
    $apptPetId = (int)$db->lastInsertId();
    return ['appointment_id' => $apptId, 'appointment_pet_id' => $apptPetId];
};

$apptA = $createAppt($pdo);
$apptB = $createAppt($pdo);

// Create a Lifetime Medical Record + Finalized Visit on Appt A with Sections 04, 05, 06
$pdo->prepare(
    "INSERT INTO medical_record (record_number, business_unit_id, pet_id, customer_id, appointment_id, appointment_pet_id, attending_employee_id, consultation_date, encounter_started_at, record_status, chief_complaint, created_by_user_id)
     VALUES (?, 2, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), 'FINALIZED', 'Routine checkup & vaccination', ?)"
)->execute(["MR-TEST-{$suffix}", $petId, $customerId, $apptA['appointment_id'], $apptA['appointment_pet_id'], $vet['employee_id'], $todayManila, $vet['user_id']]);
$mrId = (int)$pdo->lastInsertId();

$pdo->prepare(
    "INSERT INTO clinical_encounter (
        medical_record_id, business_unit_id, pet_id, customer_id, appointment_id, appointment_pet_id,
        encounter_type, visit_number, encounter_started_at, visit_status, care_track,
        attending_employee_id, finalized_by_employee_id, finalized_by_role, finalized_at
     ) VALUES (?, 2, ?, ?, ?, ?, 'INITIAL', 1, UTC_TIMESTAMP(), 'FINALIZED', 'NURSE_LED_PROCEDURE', ?, ?, 'Vet Nurse', UTC_TIMESTAMP())"
)->execute([
    $mrId, $petId, $customerId, $apptA['appointment_id'], $apptA['appointment_pet_id'],
    $vet['employee_id'], $vet['employee_id']
]);
$encId = (int)$pdo->lastInsertId();

// Section 04 treatment
$pdo->prepare(
    "INSERT INTO medical_treatment (medical_record_id, encounter_id, business_unit_id, pet_id, treatment_type, treatment_name, dosage_or_details, route, status, administered_by_employee_id, administered_at)
     VALUES (?, ?, 2, ?, 'VACCINATION', 'Anti-Rabies Vaccine', '1 mL', 'SC', 'ADMINISTERED', ?, UTC_TIMESTAMP())"
)->execute([$mrId, $encId, $petId, $vet['employee_id']]);

// Section 05 diagnostic test
$pdo->prepare(
    "INSERT INTO medical_diagnostic_test (medical_record_id, encounter_id, business_unit_id, pet_id, test_name, test_category, testing_location, status, ordered_by_employee_id)
     VALUES (?, ?, 2, ?, 'Complete Blood Count (CBC)', 'BLOOD_WORK', 'IN_HOUSE', 'COMPLETED', ?)"
)->execute([$mrId, $encId, $petId, $vet['employee_id']]);

// Section 06 prescription
$pdo->prepare(
    "INSERT INTO medical_prescription (prescription_number, medical_record_id, encounter_id, business_unit_id, pet_id, customer_id, prescribed_by_employee_id, prescribed_by_user_id, medication_name, strength, dosage, route, frequency, duration, quantity, instructions, rx_status)
     VALUES (?, ?, ?, 2, ?, ?, ?, ?, 'Amoxicillin', '250mg', '1 tablet', 'Oral (PO)', 'Twice daily', '7 days', '14 tabs', 'Give with food', 'ACTIVE')"
)->execute(["RX-{$suffix}", $mrId, $encId, $petId, $customerId, $vet['employee_id'], $vet['user_id']]);

// =========================================================================
// 3. Read-Only Consultation Reference Verification
// =========================================================================
$refA = VetClinicBillingService::loadConsultationReference($pdo, $apptA['appointment_id']);
check(
    'Consultation Reference: returns FINALIZED status, Nurse-Led care track, clinician name, and Sections 04/05/06',
    $refA['has_visit'] === true
        && $refA['visit_status'] === 'FINALIZED'
        && $refA['is_unfinalized'] === false
        && $refA['care_track_label'] === 'Nurse-Led'
        && $refA['clinician_name'] === $vet['full_name']
        && count($refA['treatments']) === 1
        && count($refA['diagnostics']) === 1
        && count($refA['prescriptions']) === 1,
    json_encode($refA)
);

$refB = VetClinicBillingService::loadConsultationReference($pdo, $apptB['appointment_id']);
check(
    'Consultation Reference: appointment without finalized visit flags is_unfinalized = true',
    $refB['is_unfinalized'] === true
);

// =========================================================================
// 4. Server-Locked Catalog Pricing & Tamper Resistance
// =========================================================================
$tamperDraft = VetClinicBillingService::saveDraft(
    $pdo,
    $apptA['appointment_id'],
    [
        [
            'item_type' => 'SERVICE',
            'service_id' => $activeSvcId,
            'quantity' => 1,
            'unit_price' => 1.00, // Tampered! Must be ignored -> 500.00
            'description' => 'Hacked Cheap Service', // Tampered! Must be ignored
        ],
        [
            'item_type' => 'MEDICATION',
            'service_id' => $activeSvcId, // Must be forced to NULL
            'description' => 'Anti-Rabies Vaccine — 1 mL',
            'quantity' => 2,
            'unit_price' => 125.00, // 2 * 125 = 250.00
        ],
    ],
    $recep['user_id'],
    $recep['employee_id']
);

check(
    'Draft Save: ignores client-tampered SERVICE price & description, enforces catalog ₱500.00, computes ₱250.00 MEDICATION and ₱750.00 Grand Total',
    $tamperDraft['ok'] === true
        && (float)$tamperDraft['invoice']['services_subtotal'] === 500.00
        && (float)$tamperDraft['invoice']['medications_subtotal'] === 250.00
        && (float)$tamperDraft['invoice']['total_amount'] === 750.00
        && (float)$tamperDraft['invoice']['service_items'][0]['unit_price'] === 500.00
        && $tamperDraft['invoice']['service_items'][0]['description'] === "General Vet Consultation {$suffix}"
        && $tamperDraft['invoice']['medication_items'][0]['service_id'] === null,
    json_encode($tamperDraft)
);

$inactiveReject = VetClinicBillingService::saveDraft(
    $pdo,
    $apptA['appointment_id'],
    [['item_type' => 'SERVICE', 'service_id' => $inactiveSvcId, 'quantity' => 1]],
    $recep['user_id'],
    $recep['employee_id']
);
check('Draft Save: rejects inactive service from catalog (422)', $inactiveReject['ok'] === false && (int)$inactiveReject['code'] === 422);

// =========================================================================
// 5. Daily Summary Baseline & Paid Settlement Alignment
// =========================================================================
$beforeMetrics = VetClinicDailySummaryService::getMetrics($pdo, 2);
$baselineSales = (float)$beforeMetrics['clinic_item_sales_today'];

$settleA = VetClinicBillingService::settleInvoice(
    $pdo,
    $apptA['appointment_id'],
    [
        'payment_method' => 'cash',
        'payment_received' => 1000.00,
        'is_waived' => 1, // Must be forced to 0 when total > 0
        'waiver_reason' => 'Should be cleared',
    ],
    $recep['user_id'],
    $recep['employee_id']
);

check(
    'Settle Invoice: marks PAID, forces is_waived=0 on non-zero total, records billed_by_employee_id, and returns separated receipt',
    $settleA['ok'] === true
        && $settleA['invoice']['is_paid'] === true
        && $settleA['invoice']['is_waived'] === false
        && $settleA['invoice']['waiver_reason'] === ''
        && (int)$settleA['invoice']['billed_by_employee_id'] === $recep['employee_id']
        && count($settleA['receipt']['service_items']) === 1
        && count($settleA['receipt']['medication_items']) === 1
        && (float)$settleA['receipt']['services_subtotal'] === 500.00
        && (float)$settleA['receipt']['medications_subtotal'] === 250.00
        && (float)$settleA['receipt']['total_amount'] === 750.00
        && $settleA['receipt']['processed_by'] === $recep['full_name']
        && str_contains((string)$settleA['receipt']['settled_at_manila'], '(PHT)'),
    json_encode($settleA)
);

// Immutability after PAID (409 Conflict)
$editPaid = VetClinicBillingService::saveDraft(
    $pdo,
    $apptA['appointment_id'],
    [['item_type' => 'MEDICATION', 'description' => 'Extra Bandage', 'quantity' => 1, 'unit_price' => 50.00]],
    $recep['user_id'],
    $recep['employee_id']
);
check('Immutability: editing a PAID invoice returns 409 Conflict', $editPaid['ok'] === false && (int)$editPaid['code'] === 409);

$reSettlePaid = VetClinicBillingService::settleInvoice(
    $pdo,
    $apptA['appointment_id'],
    ['payment_method' => 'cash', 'payment_received' => 750.00],
    $recep['user_id'],
    $recep['employee_id']
);
check('Immutability: re-settling a PAID invoice returns 409 Conflict', $reSettlePaid['ok'] === false && (int)$reSettlePaid['code'] === 409);

// Verify Daily Summary Clinic Item Sales incremented by EXACTLY ₱250.00 (excluding ₱500.00 SERVICE)
$afterMetrics = VetClinicDailySummaryService::getMetrics($pdo, 2);
$deltaSales = round((float)$afterMetrics['clinic_item_sales_today'] - $baselineSales, 2);
check(
    'Daily Summary Sync: Clinic Item Sales incremented by exactly ₱250.00 (MEDICATION only, excluding ₱500.00 SERVICE)',
    $deltaSales === 250.00,
    "before={$baselineSales}, after={$afterMetrics['clinic_item_sales_today']}, delta={$deltaSales}"
);

// =========================================================================
// 6. Zero-Total Settlement Guardrail & Waiver
// =========================================================================
$zeroNoWaive = VetClinicBillingService::settleInvoice(
    $pdo,
    $apptB['appointment_id'],
    ['items' => [], 'is_waived' => 0, 'waiver_reason' => ''],
    $recep['user_id'],
    $recep['employee_id']
);
check('Zero-Total Guardrail: blocks ₱0.00 settlement without waiver checkbox (422)', $zeroNoWaive['ok'] === false && (int)$zeroNoWaive['code'] === 422);

$zeroEmptyReason = VetClinicBillingService::settleInvoice(
    $pdo,
    $apptB['appointment_id'],
    ['items' => [], 'is_waived' => 1, 'waiver_reason' => '   '],
    $recep['user_id'],
    $recep['employee_id']
);
check('Zero-Total Guardrail: blocks ₱0.00 settlement with empty waiver_reason (422)', $zeroEmptyReason['ok'] === false && (int)$zeroEmptyReason['code'] === 422);

$zeroWaivedOk = VetClinicBillingService::settleInvoice(
    $pdo,
    $apptB['appointment_id'],
    ['items' => [], 'is_waived' => 1, 'waiver_reason' => 'Follow-up suture check — no charge'],
    $recep['user_id'],
    $recep['employee_id']
);
check(
    'Zero-Total Guardrail: allows ₱0.00 settlement with waiver checkbox + reason and records waiver metadata',
    $zeroWaivedOk['ok'] === true
        && $zeroWaivedOk['invoice']['is_paid'] === true
        && $zeroWaivedOk['invoice']['is_waived'] === true
        && $zeroWaivedOk['invoice']['waiver_reason'] === 'Follow-up suture check — no charge',
    json_encode($zeroWaivedOk)
);

$afterWaiveMetrics = VetClinicDailySummaryService::getMetrics($pdo, 2);
check(
    'Daily Summary Sync: waived ₱0.00 invoice does not alter Clinic Item Sales',
    round((float)$afterWaiveMetrics['clinic_item_sales_today'] - (float)$afterMetrics['clinic_item_sales_today'], 2) === 0.00
);

// =========================================================================
// Summary
// =========================================================================
echo "\nTOTAL: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
