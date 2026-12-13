<?php
declare(strict_types=1);

/**
 * PawCariño — Pass 4 Verification Suite:
 * Booking Overlap Enforcement (15-Minute Boundary + Nested/Enclosing Block)
 * & 20-Minute Proposal Negotiation with Zero-Cron Lazy Expiration.
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test`,
 * `vetgrpet_test_phase2_mysql`, or `vetgrpet_test_regression`).
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;
use App\Models\AppointmentScheduleValidator;
use App\Services\BookingProposalService;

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
$testDate = (new DateTimeImmutable('+14 days', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
$testDow = (int)(new DateTimeImmutable($testDate, new DateTimeZone('Asia/Manila')))->format('N');

// Ensure Unit 2 operating hours on $testDate are 08:00 - 20:00 and max overlap = 15 (restored on shutdown)
$origOh = $pdo->query("SELECT is_open, open_time, close_time FROM operating_hours WHERE business_unit_id = 2 AND day_of_week = {$testDow} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$origOverlap = $pdo->query("SELECT max_appointment_overlap_minutes FROM business_settings WHERE business_unit_id = 2 LIMIT 1")->fetchColumn();
$pdo->prepare("UPDATE operating_hours SET is_open = 1, open_time = '08:00:00', close_time = '20:00:00' WHERE business_unit_id = 2 AND day_of_week = ?")->execute([$testDow]);
$pdo->prepare("UPDATE business_settings SET max_appointment_overlap_minutes = 15 WHERE business_unit_id = 2")->execute();
register_shutdown_function(static function () use ($pdo, $testDow, $origOh, $origOverlap): void {
    try {
        if ($origOh) {
            $pdo->prepare("UPDATE operating_hours SET is_open = ?, open_time = ?, close_time = ? WHERE business_unit_id = 2 AND day_of_week = ?")
                ->execute([(int)$origOh['is_open'], $origOh['open_time'], $origOh['close_time'], $testDow]);
        }
        if ($origOverlap !== false) {
            $pdo->prepare("UPDATE business_settings SET max_appointment_overlap_minutes = ? WHERE business_unit_id = 2")->execute([(int)$origOverlap]);
        }
    } catch (Throwable $e) {
    }
});

// Verify Migration 052 schema
$expiredStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Expired' LIMIT 1")->fetchColumn();
$pendingStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Pending' LIMIT 1")->fetchColumn();
$confirmedStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1")->fetchColumn();
$completedStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Completed' LIMIT 1")->fetchColumn();
check('Schema: Expired status exists in appointment_status', $expiredStatusId > 0);

// Create test customer, pet, staff actor, and 45-min medical service
$pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, ?, ?, 'active', 0, NOW())")
    ->execute(["cust.p4.{$suffix}@test.local", "cust_p4_{$suffix}", password_hash('TestPass12345!', PASSWORD_DEFAULT)]);
$custUid = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, 'Pass4', 'Customer', '09171234567', 'active')")
    ->execute([$custUid]);
$custId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex, pet_status) VALUES (?, 'Milo', 'Dog', 'Beagle', 'male', 'active')")
    ->execute([$custId]);
$petId = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, ?, ?, 'active', 0, NOW())")
    ->execute(["recep.p4.{$suffix}@test.local", "recep_p4_{$suffix}", password_hash('TestPass12345!', PASSWORD_DEFAULT)]);
$recepUid = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, 2, 'Pass4', 'Recep', 'Receptionist', 'active')")
    ->execute([$recepUid]);
$recepEmpId = (int)$pdo->lastInsertId();

$branchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 2 ORDER BY branch_id ASC LIMIT 1")->fetchColumn();
$pdo->prepare("INSERT INTO service (service_name, service_category, base_price, estimated_duration_minutes, service_status) VALUES (?, 'medical', 500.00, 45, 'active')")
    ->execute(["Pass4 Consult {$suffix}"]);
$svcId = (int)$pdo->lastInsertId();

$createBooking = static function (PDO $db, int $statusId, string $date, ?string $time, ?string $begin, ?string $end) use ($branchId, $custId, $petId, $svcId): int {
    $db->prepare(
        "INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, preferred_date, preferred_time, appointment_begin, appointment_end)
         VALUES (2, ?, ?, ?, 'medical', ?, ?, ?, ?)"
    )->execute([$branchId, $custId, $statusId, $date, $time, $begin, $end]);
    $aid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$aid, $petId]);
    $apId = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO requested_pet_service (appointment_pet_id, service_id, requested_price) VALUES (?, ?, 500.00)")->execute([$apId, $svcId]);
    return $aid;
};

// =========================================================================
// 1. Exact 15-Minute Overlap Boundary & Nested/Enclosing Tests
// =========================================================================
// Existing appointment A: 3:00 PM - 4:30 PM (15:00 - 16:30)
$apptA = $createBooking($pdo, $confirmedStatusId, $testDate, '15:00:00', "{$testDate} 15:00:00", "{$testDate} 16:30:00");

// 2:00 PM - 3:15 PM (75 min) -> ALLOWED (15 min overlap)
$rAllowBefore = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '14:00', 75, 0, 15);
check('Overlap: 2:00 PM - 3:15 PM against 3:00 PM - 4:30 PM is ALLOWED', $rAllowBefore['valid']);

// 4:15 PM - 5:00 PM (45 min) -> ALLOWED (15 min overlap)
$rAllowAfter = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '16:15', 45, 0, 15);
check('Overlap: 4:15 PM - 5:00 PM against 3:00 PM - 4:30 PM is ALLOWED', $rAllowAfter['valid']);

// 2:00 PM - 3:16 PM (76 min) -> BLOCKED (16 min overlap) with actionable conflict message
$rBlockBefore = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '14:00', 76, 0, 15);
check('Overlap: 2:00 PM - 3:16 PM is BLOCKED with conflicting range & boundary times',
    !$rBlockBefore['valid']
    && str_contains((string)$rBlockBefore['error'], '3:00 PM')
    && str_contains((string)$rBlockBefore['error'], '4:30 PM')
    && str_contains((string)$rBlockBefore['error'], '3:15 PM')
    && str_contains((string)$rBlockBefore['error'], '4:15 PM'),
    (string)($rBlockBefore['error'] ?? '')
);

// 4:14 PM - 5:00 PM (46 min) -> BLOCKED (16 min overlap)
$rBlockAfter = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '16:14', 46, 0, 15);
check('Overlap: 4:14 PM - 5:00 PM is BLOCKED', !$rBlockAfter['valid'] && (string)$rBlockAfter['rule'] === 'max_overlap');

// Nested 3:30 PM - 3:45 PM (15 min strictly inside 3:00 PM - 4:30 PM) -> BLOCKED
$rNested = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '15:30', 15, 0, 15);
check('Overlap: Nested 3:30 PM - 3:45 PM inside 3:00 PM - 4:30 PM is BLOCKED',
    !$rNested['valid'] && (string)$rNested['rule'] === 'nested_or_enclosing'
);

// Enclosing 2:30 PM - 5:00 PM (150 min enclosing 3:00 PM - 4:30 PM) -> BLOCKED
$rEnclosing = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '14:30', 150, 0, 15);
check('Overlap: Enclosing 2:30 PM - 5:00 PM around 3:00 PM - 4:30 PM is BLOCKED',
    !$rEnclosing['valid'] && (string)$rEnclosing['rule'] === 'nested_or_enclosing'
);

// Completed appointment does NOT block
$apptCompleted = $createBooking($pdo, $completedStatusId, $testDate, '09:00:00', "{$testDate} 09:00:00", "{$testDate} 09:45:00");
$rAgainstCompleted = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '09:00', 45, 0, 15);
check('Overlap: Completed appointments are excluded from blocking pool', $rAgainstCompleted['valid']);

// =========================================================================
// 2. Staff Proposal, 20-Min Soft-Hold, Customer Accept & Counter-Proposal Cap
// =========================================================================
$apptB = $createBooking($pdo, $pendingStatusId, $testDate, '15:00:00', null, null);
$apptC = $createBooking($pdo, $pendingStatusId, $testDate, '11:00:00', null, null);

// Staff proposes 10:00 AM - 10:45 AM for apptB
$propB = BookingProposalService::proposeAlternativeTime($pdo, $apptB, 2, $testDate, '10:00', 'Earlier morning slot', $recepUid, $recepEmpId);
check('Staff proposes alternative time (10:00 AM) with 20-min UTC soft-hold',
    $propB['ok'] && !empty($propB['proposal_expires_at']) && !empty($propB['deadline_manila'])
);

// Soft-hold blocks another booking at 10:15 AM - 11:00 AM (30m overlap with 10:00-10:45)
$rSoftHoldBlocked = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '10:15', 45, $apptC, 15);
check('Soft-Hold: Unexpired proposal at 10:00 - 10:45 AM blocks competing 10:15 AM slot', !$rSoftHoldBlocked['valid']);

// Customer counter-proposes ONCE (11:30 AM) -> succeeds, count=1, status=Pending, soft-hold at 10:00 released!
$counter1 = BookingProposalService::customerCounterPropose($pdo, $apptB, $custUid, $custId, $testDate, '11:30', 'Late morning preferred');
check('Customer counter-proposal #1 succeeds (counter_proposal_count=1, status=Pending)',
    $counter1['ok'] && (int)$counter1['counter_proposal_count'] === 1
);
$rHoldReleased = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '10:15', 45, $apptC, 15);
check('Soft-Hold: Counter-proposal releases previous 10:00 AM soft-hold', $rHoldReleased['valid']);

// Staff responds with a 2nd alternative proposal (12:00 PM)
$propB2 = BookingProposalService::proposeAlternativeTime($pdo, $apptB, 2, $testDate, '12:00', 'Noon slot available', $recepUid, $recepEmpId);
check('Staff sends second alternative proposal (12:00 PM)', $propB2['ok']);

// Customer attempts 2nd counter-proposal -> BLOCKED (403)
$counter2 = BookingProposalService::customerCounterPropose($pdo, $apptB, $custUid, $custId, $testDate, '13:00', 'Try again');
check('Customer 2nd counter-proposal is BLOCKED (403 cap enforced)', !$counter2['ok'] && (int)$counter2['code'] === 403);

// Customer accepts 2nd proposal within 20 minutes -> CONFIRMED
$acceptB = BookingProposalService::customerAcceptProposal($pdo, $apptB, $custUid, $custId);
$bRow = $pdo->query("SELECT a.proposal_expires_at, a.appointment_begin, st.status_name FROM appointment a JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id WHERE a.appointment_id = {$apptB}")->fetch(PDO::FETCH_ASSOC);
check('Customer Accept Proposed Time confirms booking and clears proposal_expires_at',
    $acceptB['ok'] && $bRow['status_name'] === 'Confirmed' && $bRow['proposal_expires_at'] === null && !empty($bRow['appointment_begin'])
);

// =========================================================================
// 3. Zero-Cron Lazy Expiration & Customer Cancel Booking
// =========================================================================
$propC = BookingProposalService::proposeAlternativeTime($pdo, $apptC, 2, $testDate, '17:00', 'Late afternoon slot', $recepUid, $recepEmpId);
check('Staff proposes 5:00 PM for apptC', $propC['ok']);

// Backdate proposal_expires_at by 1 minute in UTC to simulate 20-minute timeout
$pdo->prepare("UPDATE appointment SET proposal_expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE appointment_id = ?")->execute([$apptC]);

// Calling checkSlotOverlap lazily expires apptC and frees the 5:00 PM slot!
$rAfterExpiry = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '17:00', 45, 0, 15);
$cRow = $pdo->query("SELECT a.expiration_reason, st.status_name FROM appointment a JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id WHERE a.appointment_id = {$apptC}")->fetch(PDO::FETCH_ASSOC);
check('Zero-cron lazy expiration marks overdue proposal Expired and frees the 5:00 PM slot',
    $rAfterExpiry['valid']
    && $cRow['status_name'] === 'Expired'
    && str_contains((string)$cRow['expiration_reason'], '20 minutes')
);

// Attempting to accept expired proposal fails cleanly (422)
$acceptExpired = BookingProposalService::customerAcceptProposal($pdo, $apptC, $custUid, $custId);
check('Customer Accept on Expired proposal rejected cleanly (422)', !$acceptExpired['ok'] && (int)$acceptExpired['code'] === 422);

// Customer Cancel Booking releases soft-hold
$apptD = $createBooking($pdo, $pendingStatusId, $testDate, '18:00:00', null, null);
$propD = BookingProposalService::proposeAlternativeTime($pdo, $apptD, 2, $testDate, '18:00', 'Evening slot', $recepUid, $recepEmpId);
$cancelD = BookingProposalService::customerCancelAppointment($pdo, $apptD, $custUid, $custId, 'Changed plans');
$rAfterCancel = AppointmentScheduleValidator::checkSlotOverlap($pdo, 2, $testDate, '18:00', 45, 0, 15);
check('Customer Cancel Booking cancels appointment and releases soft-hold',
    $propD['ok'] && $cancelD['ok'] && $rAfterCancel['valid']
);

// =========================================================================
// 4. Customer UI Static Assertions
// =========================================================================
$idxView = (string)file_get_contents(dirname(__DIR__) . '/app/Views/appointments/index.php');
$showView = (string)file_get_contents(dirname(__DIR__) . '/app/Views/appointments/show.php');
check('UI: Customer bookings display Processing badge and review helper copy',
    str_contains($idxView, "'Processing'")
    && str_contains($showView, "'Processing'")
    && str_contains($showView, 'Your booking is being reviewed by our')
);
check('UI: Proposal card shows 20-min deadline, live countdown, Accept, conditional Counter-Propose, and Cancel',
    str_contains($showView, 'data-proposal-deadline-banner')
    && str_contains($showView, 'data-proposal-countdown')
    && str_contains($showView, 'Accept Proposed Time')
    && str_contains($showView, 'Propose Another Time')
    && str_contains($showView, 'Cancel Booking')
    && str_contains($showView, '<?php if ($canCounter): ?>')
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
