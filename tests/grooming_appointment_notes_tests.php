<?php
declare(strict_types=1);

/**
 * Isolated DB-free tests for Grooming Services appointment notes parsing and rendering.
 * Ensures structured JSON metadata (payment method, simulated payment ref, billing, walk-in payload)
 * never leaks into Grooming Receptionist, Business Manager, or Salon Worker UI views.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Services\GroomingWorkflowService;

$passed = 0;
$failed = 0;

function assertSame($expected, $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
    } else {
        $failed++;
        echo "FAIL: {$label} (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n";
    }
}

function assertTrue(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        echo "FAIL: {$label}\n";
    }
}

// 1. Parser unit tests
$paymentOnlyRaw = json_encode([
    'preferred_payment_method' => 'gcash',
    'simulated_payment_status' => 'paid',
    'simulated_payment_ref' => 'GCASH-SIM-31B9E010B2',
]);
$parsedPayOnly = GroomingWorkflowService::parseCustomerAppointmentNotes($paymentOnlyRaw);
assertSame('', $parsedPayOnly['customer_notes'], 'Payment-only JSON produces empty customer_notes');
assertSame('', $parsedPayOnly['display_notes'], 'Payment-only JSON produces empty display_notes');
assertSame('gcash', $parsedPayOnly['preferred_payment_method'], 'Payment-only JSON preserves preferred_payment_method');

$paymentWithNoteRaw = json_encode([
    'preferred_payment_method' => 'maya',
    'simulated_payment_status' => 'paid',
    'simulated_payment_ref' => 'MAYA-SIM-9988776655',
    'customer_notes' => 'Sensitive paws, please trim gently.',
]);
$parsedPayWithNote = GroomingWorkflowService::parseCustomerAppointmentNotes($paymentWithNoteRaw);
assertSame('Sensitive paws, please trim gently.', $parsedPayWithNote['customer_notes'], 'Payment JSON extracts customer_notes cleanly');
assertSame('Sensitive paws, please trim gently.', $parsedPayWithNote['display_notes'], 'Payment JSON sets display_notes to customer_notes');

$paymentThenProposalRaw = $paymentOnlyRaw . "\n[Proposed by Receptionist: Dec 15, 2026 10:00 AM -> New Date: 2026-12-16, New Time: 14:00. Note: Full slot]";
$parsedPayProposal = GroomingWorkflowService::parseCustomerAppointmentNotes($paymentThenProposalRaw);
assertSame('', $parsedPayProposal['display_notes'], 'Payment JSON followed by proposal marker produces empty display_notes');
assertSame('gcash', $parsedPayProposal['preferred_payment_method'], 'Payment JSON followed by proposal marker still extracts preferred_payment_method');
assertSame('Full slot', $parsedPayProposal['proposal']['explanation'] ?? null, 'Proposal explanation parsed cleanly');

$walkInNoteRaw = json_encode([
    'walk_in' => true,
    'customer_type' => 'guest',
    'customer_name' => 'Walk-in Guest',
    'receptionist_notes' => 'Matting behind left ear.',
]);
$parsedWalkIn = GroomingWorkflowService::parseCustomerAppointmentNotes($walkInNoteRaw);
assertSame('', $parsedWalkIn['customer_notes'], 'Walk-in JSON leaves customer_notes empty');
assertSame('Matting behind left ear.', $parsedWalkIn['display_notes'], 'Walk-in JSON surfaces receptionist_notes in display_notes');

$plainParsed = GroomingWorkflowService::parseCustomerAppointmentNotes('Please use hypoallergenic shampoo.');
assertSame('Please use hypoallergenic shampoo.', $plainParsed['display_notes'], 'Plain text notes preserved verbatim');

// 2. Render Grooming Receptionist Requests & Calendar views
$_SESSION = ['csrf' => 'test-csrf-token'];
$renderView = static function (string $relPath, array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require APP_ROOT . '/app/Views/' . $relPath;
    return (string)ob_get_clean();
};

$recReqHtml = $renderView('grooming_receptionist/appointments.php', [
    'activeTab' => 'requests',
    'requests' => [
        [
            'appointment_id' => 163,
            'day_index' => 0,
            'status_name' => 'Pending',
            'status_badge_class' => 'warn',
            'customer_display_name' => 'Evelyn Sterling',
            'customer_id_display' => 62,
            'customer_phone' => '',
            'cust_email' => 'systemadmin@vetgrpet.local',
            'preferred_date' => '2026-12-15',
            'preferred_time' => null,
            'duration_minutes' => 60,
            'pets_summary' => 'Crut Crut (Domestic Shorthair)',
            'services_summary' => 'Teeth Brushing, Basic Bath & Dry',
            'notes' => $paymentOnlyRaw,
        ],
        [
            'appointment_id' => 164,
            'status_name' => 'Pending',
            'status_badge_class' => 'warn',
            'customer_display_name' => 'Maya Cruz',
            'customer_id_display' => 63,
            'customer_phone' => '',
            'cust_email' => 'maya@example.test',
            'preferred_date' => '2026-12-16',
            'preferred_time' => '10:00:00',
            'duration_minutes' => 60,
            'pets_summary' => 'Dawg (Domestic Shorthair)',
            'services_summary' => 'Basic Bath & Dry',
            'notes' => $paymentWithNoteRaw,
        ],
    ],
]);
assertTrue(!str_contains($recReqHtml, 'preferred_payment_method'), 'Receptionist requests view NEVER leaks preferred_payment_method JSON');
assertTrue(!str_contains($recReqHtml, 'GCASH-SIM-31B9E010B2'), 'Receptionist requests view NEVER leaks simulated_payment_ref JSON');
assertTrue(str_contains($recReqHtml, 'Sensitive paws, please trim gently.'), 'Receptionist requests view displays clean customer_notes');
assertSame(1, substr_count($recReqHtml, 'Customer Notes'), 'Receptionist requests view hides Customer Notes when only payment metadata exists');

// 3. Render Grooming Manager Calendar partial
$mgrCalHtml = $renderView('manager/_appointments_calendar.php', [
    'unitName' => 'Grooming Services',
    'appointmentsBasePath' => '/manager/appointments',
    'unitQuery' => '',
    'prevWeekStart' => '2026-12-08',
    'nextWeekStart' => '2026-12-22',
    'todayWeekStart' => '2026-12-15',
    'isCurrentWeek' => true,
    'rangeHeading' => 'Dec 15 – Dec 21, 2026',
    'monthPickerValue' => '2026-12',
    'weekDays' => [],
    'gridStartHour' => 8,
    'gridEndHour' => 20,
    'gridHeightPx' => 720,
    'appointmentsByDate' => [],
    'allVisibleAppointments' => [
        [
            'appointment_id' => 163,
            'day_index' => 0,
            'status_name' => 'Confirmed',
            'badge_class' => 'ok',
            'formatted_date' => 'Dec 15, 2026',
            'time_coverage' => '10:00 AM - 11:00 AM',
            'duration_minutes' => 60,
            'customer_name' => 'Evelyn Sterling',
            'customer_phone' => '',
            'pet_summary' => 'Crut Crut (Domestic Shorthair)',
            'services_summary' => 'Teeth Brushing',
            'assigned_employee' => '',
            'notes' => $paymentOnlyRaw,
        ],
        [
            'appointment_id' => 165,
            'day_index' => 0,
            'status_name' => 'Confirmed',
            'badge_class' => 'ok',
            'formatted_date' => 'Dec 15, 2026',
            'time_coverage' => '1:00 PM - 2:00 PM',
            'duration_minutes' => 60,
            'customer_name' => 'Walk-in Guest',
            'customer_phone' => '',
            'pet_summary' => 'Mochi (Poodle)',
            'services_summary' => 'Full Grooming',
            'assigned_employee' => '',
            'notes' => $walkInNoteRaw,
        ],
    ],
    'selectedApptId' => null,
    'startDateStr' => '2026-12-15',
]);
assertTrue(!str_contains($mgrCalHtml, 'preferred_payment_method'), 'Manager calendar NEVER leaks payment JSON');
assertTrue(!str_contains($mgrCalHtml, 'walk_in'), 'Manager calendar NEVER leaks walk-in JSON');
assertTrue(str_contains($mgrCalHtml, 'Matting behind left ear.'), 'Manager calendar displays walk-in receptionist_notes cleanly');

// 4. Render Salon Worker appointment detail partial
$staffDetailHtml = $renderView('staff/_appointment_detail_parts.php', [
    'a' => [
        'appointment_id' => 163,
        'status_name' => 'Confirmed',
        'first_name' => 'Evelyn',
        'last_name' => 'Sterling',
        'phone' => '',
        'preferred_date' => '2026-12-15',
        'preferred_time' => '10:00:00',
        'created_at' => '2026-12-15 09:00:00',
        'notes' => $paymentOnlyRaw,
    ],
    'lines' => [],
    'pets' => [],
    'isModalRender' => true,
]);
assertTrue(!str_contains($staffDetailHtml, 'preferred_payment_method'), 'Salon worker detail view NEVER leaks payment JSON');
assertTrue(!str_contains($staffDetailHtml, 'GCASH-SIM-31B9E010B2'), 'Salon worker detail view NEVER leaks simulated_payment_ref JSON');
assertTrue(!str_contains($staffDetailHtml, 'appt-details-notes'), 'Salon worker detail view hides Notes block when only payment metadata exists');

// 5. Strictly DB-free check
$dbRef = new ReflectionClass(Database::class);
$pdoProp = $dbRef->getProperty('pdo');
$pdoProp->setAccessible(true);
assertSame(null, $pdoProp->getValue(), 'Database::$pdo remains strictly null (zero live DB connections)');

echo "Grooming Appointment Notes Tests: {$passed} passed, {$failed} failed.\n";
if ($failed > 0) {
    exit(1);
}
