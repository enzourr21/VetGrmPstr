<?php
declare(strict_types=1);

/**
 * Regression & security test suite for the Veterinary Clinic Veterinarian Workspace:
 *  1. Patient access & Veterinary Clinic data isolation (Grooming / Pet Store / unrelated pet exclusion)
 *  2. Server-side & service-level authorization consistency (Lead Vet == Associate Vet; Nurse/Assistant/Receptionist/Oversight isolation; CSRF coverage)
 *  3. Database-level composite FK & CHECK constraint integrity (Migration 035)
 *  4. Clinical lifecycle, finalized-record revision preservation, and zero treatment-to-billing linkage
 */

require_once __DIR__ . '/../app/bootstrap.php';
restore_exception_handler();
restore_error_handler();

use App\Controllers\AuthController;
use App\Core\Database;
use App\Models\AdminAccountService;
use App\Services\InterfaceSwitcherService;
use App\Services\VeterinarianClinicalService;

$db = Database::pdo();
$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "PASS  $label\n";
    } else {
        $failed++;
        echo "FAIL  $label" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

function expectSqlFailure(PDO $db, string $sql, array $params = []): bool
{
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return false;
    } catch (PDOException) {
        return true;
    }
}

$sfx = bin2hex(random_bytes(4));
$pwHash = password_hash('VetSecTest123!', PASSWORD_BCRYPT);

$createdUsers = [];
$createdEmps = [];
$createdCustomers = [];
$createdPets = [];
$createdAppts = [];
$createdOrders = [];
$createdRecords = [];
$createdInvitations = [];

$makeStaff = static function (string $email, int $unitId, string $position, array $roles) use ($db, $pwHash, &$createdUsers, &$createdEmps): array {
    $db->prepare("INSERT INTO user_account (email, password_hash, account_status, is_super_admin) VALUES (?, ?, 'active', 0)")
        ->execute([$email, $pwHash]);
    $uid = (int)$db->lastInsertId();
    $createdUsers[] = $uid;

    $db->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, 'Test', ?, ?, 'active')")
        ->execute([$uid, $unitId, preg_replace('/[^A-Za-z0-9]/', '', $position), $position]);
    $eid = (int)$db->lastInsertId();
    $createdEmps[] = $eid;

    foreach ($roles as $rn) {
        $rid = (int)$db->query("SELECT role_id FROM role WHERE role_name = " . $db->quote($rn))->fetchColumn();
        if ($rid > 0) {
            $db->prepare('INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)')
                ->execute([$uid, $rid, $unitId]);
        }
    }
    return [$uid, $eid];
};

$makeCustomerPet = static function (string $email, string $first, string $last, string $petName, string $species = 'Dog') use ($db, $pwHash, &$createdUsers, &$createdCustomers, &$createdPets): array {
    $db->prepare("INSERT INTO user_account (email, password_hash, account_status, is_super_admin) VALUES (?, ?, 'active', 0)")
        ->execute([$email, $pwHash]);
    $uid = (int)$db->lastInsertId();
    $createdUsers[] = $uid;

    $db->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, ?, ?, '09170000001', 'active')")
        ->execute([$uid, $first, $last]);
    $cid = (int)$db->lastInsertId();
    $createdCustomers[] = $cid;

    $db->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex, weight_kg, pet_status) VALUES (?, ?, ?, 'Mixed', 'male', 10.00, 'active')")
        ->execute([$cid, $petName, $species]);
    $pid = (int)$db->lastInsertId();
    $createdPets[] = $pid;

    return [$uid, $cid, $pid];
};

try {
    // -------------------------------------------------------------------------
    // Setup test actors across roles & business units
    // -------------------------------------------------------------------------
    [$leadUid, $leadEid] = $makeStaff("sec_lead_$sfx@test.invalid", 2, 'Lead Veterinarian', ['VETERINARIAN_WORKSPACE']);
    [$assocUid, $assocEid] = $makeStaff("sec_assoc_$sfx@test.invalid", 2, 'Associate Veterinarian', ['VETERINARIAN_WORKSPACE']);
    [$legacyVetUid, $legacyVetEid] = $makeStaff("sec_legacyvet_$sfx@test.invalid", 2, 'Associate Vet', ['VETERINARIAN']);
    [$nurseUid, $nurseEid] = $makeStaff("sec_nurse_$sfx@test.invalid", 2, 'Veterinary Nurse', ['VETERINARY_NURSE_WORKSPACE', 'NURSE']);
    [$assistUid, $assistEid] = $makeStaff("sec_assist_$sfx@test.invalid", 2, 'Assistant Nurse', ['VETERINARY_TECHNICIAN_WORKSPACE', 'TECHNICIAN']);
    [$recUid, $recEid] = $makeStaff("sec_rec_$sfx@test.invalid", 2, 'Receptionist', ['RECEPTIONIST']);
    [$bmUid, $bmEid] = $makeStaff("sec_bm_$sfx@test.invalid", 2, 'Business Manager', ['BUSINESS_MANAGER']);
    [$sysUid, $sysEid] = $makeStaff("sec_sys_$sfx@test.invalid", 2, 'System Administrator', ['SYSTEM_ADMINISTRATOR']);
    [$psUid, $psEid] = $makeStaff("sec_ps_$sfx@test.invalid", 1, 'Receptionist', ['RECEPTIONIST']);
    [$grUid, $grEid] = $makeStaff("sec_gr_$sfx@test.invalid", 3, 'Stylist', ['STYLIST_WORKSPACE']);
    [$unacceptedUid, $unacceptedEid] = $makeStaff("sec_unacc_$sfx@test.invalid", 2, 'Associate Veterinarian', ['VETERINARIAN_WORKSPACE']);

    // Add a pending (unaccepted) legacy-quarantined invitation linked to $unacceptedUid
    $db->prepare(
        "INSERT INTO employee_invitation (business_unit_id, employee_id, user_account_id, invited_email, first_name, last_name, position_name, token_hash, status, expires_at, is_legacy_quarantined, created_at, updated_at)
         VALUES (2, ?, ?, ?, 'Test', 'Unaccepted', 'Associate Veterinarian', ?, 'pending', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 DAY), 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
    )->execute([$unacceptedEid, $unacceptedUid, "sec_unacc_$sfx@test.invalid", hash('sha256', 'tok_' . $sfx)]);
    $createdInvitations[] = (int)$db->lastInsertId();

    $superAdminUid = (int)$db->query("SELECT user_account_id FROM user_account WHERE is_super_admin = 1 AND account_status = 'active' LIMIT 1")->fetchColumn();

    // Setup pets representing each business unit relationship
    [, $vetCustId, $vetPetId] = $makeCustomerPet("sec_vetcust_$sfx@test.invalid", 'Elena', 'VetOwner', "VetPatient_$sfx", 'Dog');
    [, $histCustId, $histPetId] = $makeCustomerPet("sec_histcust_$sfx@test.invalid", 'Marco', 'HistOwner', "HistPatient_$sfx", 'Cat');
    [, $groomCustId, $groomPetId] = $makeCustomerPet("sec_groomcust_$sfx@test.invalid", 'Gina', 'GroomOwner', "GroomOnly_$sfx", 'Dog');
    [, $storeCustId, $storePetId] = $makeCustomerPet("sec_storecust_$sfx@test.invalid", 'Paulo', 'StoreOwner', "StoreOnly_$sfx", 'Cat');
    [, $unrelCustId, $unrelPetId] = $makeCustomerPet("sec_unrelcust_$sfx@test.invalid", 'Una', 'UnrelOwner', "Unrelated_$sfx", 'Rabbit');

    $branchId = (int)$db->query('SELECT branch_id FROM branch LIMIT 1')->fetchColumn();
    $confirmedId = (int)$db->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed'")->fetchColumn();
    $medSvcId = (int)$db->query("SELECT service_id FROM service WHERE service_category = 'medical' LIMIT 1")->fetchColumn();
    $groomSvcId = (int)$db->query("SELECT service_id FROM service WHERE service_category = 'grooming' LIMIT 1")->fetchColumn();

    // 1) Vet Clinic medical appointment for $vetPetId assigned to Associate Vet
    $db->prepare("INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, preferred_date, preferred_time) VALUES (2, ?, ?, ?, 'medical', CURDATE(), '09:30:00')")
        ->execute([$branchId, $vetCustId, $confirmedId]);
    $vetApptId = (int)$db->lastInsertId();
    $createdAppts[] = $vetApptId;
    $db->prepare('INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)')->execute([$vetApptId, $vetPetId]);
    $vetApId = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO performed_service (appointment_pet_id, service_id, performed_price, quantity, performed_status, performer_employee_id) VALUES (?, ?, 500.00, 1, 'pending', ?)")
        ->execute([$vetApId, $medSvcId, $assocEid]);

    // 2) Grooming-only appointment for $groomPetId (Unit 3, grooming)
    $db->prepare("INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, preferred_date, preferred_time) VALUES (3, ?, ?, ?, 'grooming', CURDATE(), '10:00:00')")
        ->execute([$branchId, $groomCustId, $confirmedId]);
    $groomApptId = (int)$db->lastInsertId();
    $createdAppts[] = $groomApptId;
    $db->prepare('INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)')->execute([$groomApptId, $groomPetId]);
    if ($groomSvcId > 0) {
        $groomApId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO performed_service (appointment_pet_id, service_id, performed_price, quantity, performed_status, performer_employee_id) VALUES (?, ?, 300.00, 1, 'pending', ?)")
            ->execute([$groomApId, $groomSvcId, $grEid]);
    }

    // 3) Pet Store-only order for $storeCustId (Unit 1)
    $db->prepare("INSERT INTO customer_order (business_unit_id, branch_id, customer_id, fulfillment_method, order_status, subtotal_amount, total_amount) VALUES (1, ?, ?, 'pickup', 'pending', 100.00, 100.00)")
        ->execute([$branchId, $storeCustId]);
    $createdOrders[] = (int)$db->lastInsertId();

    // 4) Historical Vet Clinic patient ($histPetId) with a prior finalized medical record & ZERO appointments
    $db->prepare(
        "INSERT INTO medical_record (
            record_number, business_unit_id, appointment_id, appointment_pet_id,
            pet_id, customer_id, attending_employee_id, consultation_date, record_status,
            chief_complaint, soap_subjective, soap_assessment, soap_plan,
            finalized_at, finalized_by_employee_id, finalized_by_user_id, created_by_user_id, updated_by_user_id
        ) VALUES (?, 2, NULL, NULL, ?, ?, ?, DATE_SUB(CURDATE(), INTERVAL 30 DAY), 'FINALIZED',
                  'Historical vaccine', 'Routine visit', 'Healthy', 'Annual booster',
                  NOW(), ?, ?, ?, ?)"
    )->execute(["MR-HIST-$sfx", $histPetId, $histCustId, $leadEid, $leadEid, $leadUid, $leadUid, $leadUid]);
    $histRecId = (int)$db->lastInsertId();
    $createdRecords[] = $histRecId;

    // =========================================================================
    // SECTION A: PATIENT ACCESS & VETERINARY CLINIC DATA ISOLATION
    // =========================================================================
    $clinicDir = VeterinarianClinicalService::listPatients($db, 'clinic', $sfx);
    $clinicIds = array_map('intval', array_column($clinicDir['patients'], 'pet_id'));
    $allAttemptDir = VeterinarianClinicalService::listPatients($db, 'all', $sfx);
    $allAttemptIds = array_map('intval', array_column($allAttemptDir['patients'], 'pet_id'));
    $searchRows = VeterinarianClinicalService::searchPatients($db, $sfx, 50);
    $searchIds = array_map('intval', array_column($searchRows, 'pet_id'));

    check('Vet Clinic appointment patient appears in directory & search', in_array($vetPetId, $clinicIds, true) && in_array($vetPetId, $searchIds, true));
    check('Historical Vet Clinic patient (record only, no current appt) appears in directory & search', in_array($histPetId, $clinicIds, true) && in_array($histPetId, $searchIds, true));
    check('Grooming-only pet NEVER appears in directory, scope=all, or search', !in_array($groomPetId, $clinicIds, true) && !in_array($groomPetId, $allAttemptIds, true) && !in_array($groomPetId, $searchIds, true));
    check('Pet Store-only pet NEVER appears in directory, scope=all, or search', !in_array($storePetId, $clinicIds, true) && !in_array($storePetId, $allAttemptIds, true) && !in_array($storePetId, $searchIds, true));
    check('Unrelated pet NEVER appears in directory or search', !in_array($unrelPetId, $clinicIds, true) && !in_array($unrelPetId, $searchIds, true));

    check('getPatientProfile() succeeds for Vet Clinic patient', VeterinarianClinicalService::getPatientProfile($db, $vetPetId) !== null);
    $histProfile = VeterinarianClinicalService::getPatientProfile($db, $histPetId);
    check('getPatientProfile() preserves historical Vet Clinic patient & records', $histProfile !== null && count($histProfile['medical_records']) === 1);
    check('Direct getPatientProfile() REJECTS Grooming-only pet', VeterinarianClinicalService::getPatientProfile($db, $groomPetId) === null);
    check('Direct getPatientProfile() REJECTS Pet Store-only pet', VeterinarianClinicalService::getPatientProfile($db, $storePetId) === null);
    check('Direct getPatientProfile() REJECTS unrelated pet', VeterinarianClinicalService::getPatientProfile($db, $unrelPetId) === null);

    // Direct createMedicalRecord for Grooming-only / unrelated pet must be blocked
    $groomChartRes = VeterinarianClinicalService::createMedicalRecord($db, ['pet_id' => $groomPetId], $leadUid, $leadEid);
    check('Direct createMedicalRecord() REJECTS Grooming-only pet (403)', $groomChartRes['ok'] === false && ($groomChartRes['code'] ?? 0) === 403);
    $unrelChartRes = VeterinarianClinicalService::createMedicalRecord($db, ['pet_id' => $unrelPetId], $assocUid, $assocEid);
    check('Direct createMedicalRecord() REJECTS unrelated pet (403)', $unrelChartRes['ok'] === false && ($unrelChartRes['code'] ?? 0) === 403);

    // =========================================================================
    // SECTION B: AUTHORIZATION, LEAD/ASSOCIATE PARITY, & OVERSIGHT ISOLATION
    // =========================================================================
    check('AdminAccountService maps Lead/Associate Vet variants identically to VETERINARIAN_WORKSPACE',
        AdminAccountService::initialRoleForPosition('Lead Veterinarian') === 'VETERINARIAN_WORKSPACE'
        && AdminAccountService::initialRoleForPosition('Lead Vet') === 'VETERINARIAN_WORKSPACE'
        && AdminAccountService::initialRoleForPosition('Associate Veterinarian') === 'VETERINARIAN_WORKSPACE'
        && AdminAccountService::initialRoleForPosition('Associate Vet') === 'VETERINARIAN_WORKSPACE'
    );
    check('Lead Vet and Associate Vet pass assertAuthorizedVeterinarianActor identically',
        VeterinarianClinicalService::assertAuthorizedVeterinarianActor($db, $leadUid, $leadEid)['ok'] === true
        && VeterinarianClinicalService::assertAuthorizedVeterinarianActor($db, $assocUid, $assocEid)['ok'] === true
        && VeterinarianClinicalService::assertAuthorizedVeterinarianActor($db, $legacyVetUid, $legacyVetEid)['ok'] === true
    );
    check('Lead Vet and Associate Vet land on identical /vetclinic/vet/overview',
        AuthController::resolveEmployeeLandingFor($db, $leadUid, false) === '/vetclinic/vet/overview'
        && AuthController::resolveEmployeeLandingFor($db, $assocUid, false) === '/vetclinic/vet/overview'
    );

    // Non-veterinarian roles + unaccepted invitation + cross-unit staff + Super Admin oversight denied clinical writes
    foreach ([
        'Vet Nurse' => [$nurseUid, $nurseEid],
        'Vet Assistant' => [$assistUid, $assistEid],
        'Receptionist' => [$recUid, $recEid],
        'Business Manager' => [$bmUid, $bmEid],
        'System Administrator' => [$sysUid, $sysEid],
        'Pet Store staff' => [$psUid, $psEid],
        'Grooming staff' => [$grUid, $grEid],
        'Unaccepted invitation vet' => [$unacceptedUid, $unacceptedEid],
        'Super Admin read-only oversight (no Unit 2 vet assignment)' => [$superAdminUid, null],
        'Mismatched user/employee pair' => [$nurseUid, $leadEid],
    ] as $roleLabel => [$u, $e]) {
        $a = VeterinarianClinicalService::assertAuthorizedVeterinarianActor($db, $u, $e);
        check("$roleLabel REJECTED (403) by service authorization guard", $a['ok'] === false && $a['code'] === 403);
    }

    // Verify Super Admin oversight cannot write via createMedicalRecord / updateConsultationStatus
    $saWriteRec = VeterinarianClinicalService::createMedicalRecord($db, ['pet_id' => $vetPetId, 'appointment_id' => $vetApptId], $superAdminUid, null);
    check('Super Admin oversight REJECTED (403) from creating medical record', $saWriteRec['ok'] === false && ($saWriteRec['code'] ?? 0) === 403);
    $saApptMut = VeterinarianClinicalService::updateConsultationStatus($db, $vetApptId, 'In Progress', $superAdminUid, null, true);
    check('Super Admin oversight REJECTED (403) from mutating consultation status', $saApptMut['ok'] === false && ($saApptMut['code'] ?? 0) === 403);
    // While oversight CAN still view appointments read-only
    $saApptRead = VeterinarianClinicalService::getAppointmentDetail($db, $vetApptId, null, true);
    check('Super Admin oversight retains explicit read-only appointment visibility', $saApptRead['ok'] === true);

    // Unassigned Lead Vet cannot inspect, update status, or create chart linked to Associate Vet's appointment
    $unassignedRead = VeterinarianClinicalService::getAppointmentDetail($db, $vetApptId, $leadEid, false);
    check('Unassigned veterinarian REJECTED (403) from another vet appointment detail', $unassignedRead['ok'] === false && $unassignedRead['code'] === 403);
    $unassignedLink = VeterinarianClinicalService::createMedicalRecord($db, ['pet_id' => $vetPetId, 'appointment_id' => $vetApptId], $leadUid, $leadEid);
    check('Unassigned veterinarian REJECTED (403) from linking chart to another vet appointment', $unassignedLink['ok'] === false && ($unassignedLink['code'] ?? 0) === 403);

    // Cross-unit business_unit_id rejected even on direct service call
    $crossUnitCall = VeterinarianClinicalService::createMedicalRecord($db, ['pet_id' => $vetPetId, 'business_unit_id' => 3], $assocUid, $assocEid);
    check('Direct service call with business_unit_id=3 REJECTED (422)', $crossUnitCall['ok'] === false && ($crossUnitCall['code'] ?? 0) === 422);

    // Static verification that EVERY POST route under /vetclinic/vet/* enforces requireVeterinarianClinicalWriter() + CSRF::check()
    $indexSrc = (string)file_get_contents(APP_ROOT . '/public/index.php');
    $ctrlSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/VeterinarianController.php');
    preg_match_all("/->post\('(\/vetclinic\/vet[^']*)',\s*'VeterinarianController',\s*'(\w+)'\)/", $indexSrc, $postMatches, PREG_SET_ORDER);
    $allPostProtected = count($postMatches) >= 10;
    foreach ($postMatches as $pm) {
        $method = $pm[2];
        if (preg_match('/public function ' . preg_quote($method, '/') . '\([^)]*\): void\s*\{(.*?)\n    \}/s', $ctrlSrc, $mBody)) {
            $body = $mBody[1];
            if (!str_contains($body, 'requireVeterinarianClinicalWriter()') || !str_contains($body, 'CSRF::check()')) {
                $allPostProtected = false;
            }
        } else {
            $allPostProtected = false;
        }
    }
    check('Every POST /vetclinic/vet/* route enforces requireVeterinarianClinicalWriter() + CSRF::check()', $allPostProtected);

    // =========================================================================
    // SECTION C: FULL VALID CLINICAL WORKFLOW (ASSOCIATE VET + LEAD VET EQUALITY)
    // =========================================================================
    $invCountBefore = (int)$db->query('SELECT COUNT(*) FROM service_invoice')->fetchColumn();
    $invItemBefore = (int)$db->query('SELECT COUNT(*) FROM invoice_item')->fetchColumn();

    // Associate Vet creates chart linked to their assigned Vet Clinic appointment
    $recRes = VeterinarianClinicalService::createMedicalRecord($db, [
        'pet_id' => $vetPetId,
        'appointment_id' => $vetApptId,
        'consultation_date' => date('Y-m-d'),
        'chief_complaint' => 'Wellness exam & mild cough',
        'weight_kg' => '10.20',
        'temperature_c' => '38.6',
        'heart_rate_bpm' => '105',
        'soap_subjective' => 'Mild dry cough for 2 days.',
        'soap_objective' => 'Lungs clear on auscultation.',
    ], $assocUid, $assocEid);
    check('Associate Vet creates valid medical record linked to assigned Vet Clinic appointment', $recRes['ok'] === true);
    $recId = (int)$recRes['medical_record_id'];
    $createdRecords[] = $recId;

    // Lead Vet orders diagnostic, enters result, logs treatment, issues prescription, finalizes, and Associate Vet revises
    $diagOrd = VeterinarianClinicalService::orderDiagnosticTest($db, $recId, ['test_name' => 'CBC Wellness Panel', 'test_category' => 'BLOOD_WORK', 'mark_awaiting' => '1'], $leadUid, $leadEid);
    check('Lead Vet orders diagnostic test on shared clinic chart', $diagOrd['ok'] === true);
    $diagId = (int)$diagOrd['diagnostic_test_id'];

    $diagRes = VeterinarianClinicalService::recordDiagnosticResult($db, $diagId, ['status' => 'COMPLETED', 'result_summary' => 'Within reference limits.', 'mark_reviewed' => '1'], $assocUid, $assocEid);
    check('Associate Vet enters & reviews diagnostic result', $diagRes['ok'] === true);

    $trRes = VeterinarianClinicalService::addTreatment($db, $recId, ['treatment_name' => 'Antitussive Syrup Dose', 'treatment_type' => 'MEDICATION_ADMINISTERED', 'status' => 'ADMINISTERED'], $leadUid, $leadEid);
    check('Lead Vet records clinical treatment with zero billing linkage',
        $trRes['ok'] === true
        && (int)$db->query('SELECT COUNT(*) FROM service_invoice')->fetchColumn() === $invCountBefore
        && (int)$db->query('SELECT COUNT(*) FROM invoice_item')->fetchColumn() === $invItemBefore
    );

    $rxRes = VeterinarianClinicalService::issuePrescription($db, $recId, [
        'medication_name' => 'Doxycycline',
        'dosage' => '50 mg',
        'frequency' => 'BID',
        'duration' => '7 days',
        'instructions' => 'Give with food.',
    ], $assocUid, $assocEid);
    check('Associate Vet issues prescription', $rxRes['ok'] === true);

    $finRes = VeterinarianClinicalService::finalizeRecord($db, $recId, [
        'weight_kg' => '10.20',
        'temperature_c' => '38.6',
        'heart_rate_bpm' => '105',
        'chief_complaint' => 'Wellness exam & mild cough',
        'soap_subjective' => 'Mild dry cough for 2 days.',
        'soap_objective' => 'Lungs clear on auscultation.',
        'soap_assessment' => 'Mild infectious tracheobronchitis.',
        'soap_plan' => '7-day oral Doxycycline; recheck if cough persists.',
    ], $assocUid, $assocEid);
    check('Associate Vet finalizes medical record', $finRes['ok'] === true);

    $revRes = VeterinarianClinicalService::reviseFinalizedRecord($db, $recId, [
        'weight_kg' => '10.20',
        'temperature_c' => '38.6',
        'heart_rate_bpm' => '105',
        'chief_complaint' => 'Wellness exam & mild cough',
        'soap_subjective' => 'Mild dry cough for 2 days.',
        'soap_objective' => 'Lungs clear on auscultation.',
        'soap_assessment' => 'Mild infectious tracheobronchitis; CBC unremarkable.',
        'soap_plan' => '7-day oral Doxycycline; isolate from other dogs for 10 days.',
    ], 'Added CBC confirmation and isolation guidance.', $leadUid, $leadEid);
    check('Lead Vet revises finalized record preserving Rev #0 & Rev #1', $revRes['ok'] === true && $revRes['revision_number'] === 1);

    // =========================================================================
    // SECTION D: DATABASE-LEVEL INTEGRITY CONSTRAINTS (MIGRATION 035)
    // =========================================================================
    check('DB REJECTS medical_record with business_unit_id = 3 (Grooming)',
        expectSqlFailure($db,
            "INSERT INTO medical_record (record_number, business_unit_id, pet_id, customer_id, consultation_date) VALUES (?, 3, ?, ?, CURDATE())",
            ["MR-BAD-BU-$sfx", $groomPetId, $groomCustId]
        )
    );

    check('DB REJECTS medical_record with mismatched pet_id / customer_id owner',
        expectSqlFailure($db,
            "INSERT INTO medical_record (record_number, business_unit_id, pet_id, customer_id, consultation_date) VALUES (?, 2, ?, ?, CURDATE())",
            ["MR-BAD-OWN-$sfx", $vetPetId, $unrelCustId]
        )
    );

    check('DB REJECTS medical_record with appointment_id set and appointment_pet_id NULL',
        expectSqlFailure($db,
            "INSERT INTO medical_record (record_number, business_unit_id, appointment_id, appointment_pet_id, pet_id, customer_id, consultation_date) VALUES (?, 2, ?, NULL, ?, ?, CURDATE())",
            ["MR-BAD-PAIR-$sfx", $vetApptId, $vetPetId, $vetCustId]
        )
    );

    check('DB REJECTS medical_record linking Grooming appointment (Unit 3)',
        expectSqlFailure($db,
            "INSERT INTO medical_record (record_number, business_unit_id, appointment_id, appointment_pet_id, pet_id, customer_id, consultation_date) VALUES (?, 2, ?, ?, ?, ?, CURDATE())",
            ["MR-BAD-GR-$sfx", $groomApptId, $vetApId, $groomPetId, $groomCustId]
        )
    );

    check('DB REJECTS medical_record linking Vet Clinic appointment with wrong pet_id',
        expectSqlFailure($db,
            "INSERT INTO medical_record (record_number, business_unit_id, appointment_id, appointment_pet_id, pet_id, customer_id, consultation_date) VALUES (?, 2, ?, ?, ?, ?, CURDATE())",
            ["MR-BAD-AP-$sfx", $vetApptId, $vetApId, $histPetId, $histCustId]
        )
    );

    check('DB REJECTS medical_record with Pet Store (Unit 1) attending_employee_id',
        expectSqlFailure($db,
            "INSERT INTO medical_record (record_number, business_unit_id, pet_id, customer_id, attending_employee_id, consultation_date) VALUES (?, 2, ?, ?, ?, CURDATE())",
            ["MR-BAD-EMP-$sfx", $vetPetId, $vetCustId, $psEid]
        )
    );

    check('DB REJECTS medical_diagnostic_test referencing different pet_id than parent medical_record',
        expectSqlFailure($db,
            "INSERT INTO medical_diagnostic_test (medical_record_id, business_unit_id, pet_id, test_name) VALUES (?, 2, ?, 'Spoofed Test')",
            [$recId, $histPetId]
        )
    );

    check('DB REJECTS medical_treatment referencing different pet_id than parent medical_record',
        expectSqlFailure($db,
            "INSERT INTO medical_treatment (medical_record_id, business_unit_id, pet_id, treatment_name) VALUES (?, 2, ?, 'Spoofed Treatment')",
            [$recId, $histPetId]
        )
    );

    check('DB REJECTS medical_prescription referencing different pet_id than parent medical_record',
        expectSqlFailure($db,
            "INSERT INTO medical_prescription (prescription_number, medical_record_id, business_unit_id, pet_id, customer_id, prescribed_by_employee_id, prescribed_by_user_id, medication_name, dosage, frequency, duration, instructions) VALUES (?, ?, 2, ?, ?, ?, ?, 'SpoofRx', '1 tab', 'SID', '5d', 'Test')",
            ["RX-BAD-PET-$sfx", $recId, $histPetId, $histCustId, $assocEid, $assocUid]
        )
    );

    check('DB REJECTS medical_prescription with Grooming (Unit 3) prescriber employee',
        expectSqlFailure($db,
            "INSERT INTO medical_prescription (prescription_number, medical_record_id, business_unit_id, pet_id, customer_id, prescribed_by_employee_id, prescribed_by_user_id, medication_name, dosage, frequency, duration, instructions) VALUES (?, ?, 2, ?, ?, ?, ?, 'SpoofRx2', '1 tab', 'SID', '5d', 'Test')",
            ["RX-BAD-EMP-$sfx", $recId, $vetPetId, $vetCustId, $grEid, $grUid]
        )
    );

    check('DB REJECTS medical_record_revision with Pet Store (Unit 1) actor_employee_id',
        expectSqlFailure($db,
            "INSERT INTO medical_record_revision (medical_record_id, business_unit_id, revision_number, event_type, revision_reason, snapshot_json, actor_employee_id, actor_user_id) VALUES (?, 2, 99, 'REVISED', 'Spoof', '{}', ?, ?)",
            [$recId, $psEid, $psUid]
        )
    );

    // Service-level invalid appointment/pet combination check
    $badApptPet = VeterinarianClinicalService::createMedicalRecord($db, [
        'pet_id' => $histPetId,
        'appointment_id' => $vetApptId,
    ], $assocUid, $assocEid);
    check('Service REJECTS invalid appointment/pet combination (422)', $badApptPet['ok'] === false && ($badApptPet['code'] ?? 0) === 422);

} catch (\Throwable $e) {
    $failed++;
    echo 'EXCEPTION: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    foreach ($createdRecords as $rid) {
        $db->prepare('DELETE FROM medical_record WHERE medical_record_id = ?')->execute([$rid]);
    }
    foreach ($createdAppts as $aid) {
        $db->prepare('DELETE ps FROM performed_service ps JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id WHERE ap.appointment_id = ?')->execute([$aid]);
        $db->prepare('DELETE FROM appointment_pet WHERE appointment_id = ?')->execute([$aid]);
        $db->prepare('DELETE FROM appointment WHERE appointment_id = ?')->execute([$aid]);
    }
    foreach ($createdOrders as $oid) {
        $db->prepare('DELETE FROM customer_order WHERE order_id = ?')->execute([$oid]);
    }
    foreach ($createdInvitations as $iid) {
        $db->prepare('DELETE FROM employee_invitation WHERE invitation_id = ?')->execute([$iid]);
    }
    foreach ($createdPets as $pid) {
        $db->prepare('DELETE FROM pet WHERE pet_id = ?')->execute([$pid]);
    }
    foreach ($createdCustomers as $cid) {
        $db->prepare('DELETE FROM customer WHERE customer_id = ?')->execute([$cid]);
    }
    foreach ($createdUsers as $uid) {
        $db->prepare('DELETE FROM audit_log WHERE actor_user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM account_role WHERE user_account_id = ?')->execute([$uid]);
    }
    foreach ($createdEmps as $eid) {
        $db->prepare('DELETE FROM employee WHERE employee_id = ?')->execute([$eid]);
    }
    foreach ($createdUsers as $uid) {
        $db->prepare('DELETE FROM user_account WHERE user_account_id = ?')->execute([$uid]);
    }
}

echo "\nSUMMARY: $passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
