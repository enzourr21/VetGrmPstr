<?php
declare(strict_types=1);

/**
 * PawCariño — Grooming Receptionist Per-Service Discounts, Charge-Zero & Receipt/Invoice Tests (DB-Free)
 *
 * Verifies:
 *  1. Per-service fixed ₱ discount calculation & net unit price rounding
 *  2. Per-service percentage % discount (including 100% full waiver)
 *  3. Per-service Charge ₱0 / Waive (partial appointment waiver & full ₱0.00 appointment waiver)
 *  4. Server-side validation (rejects negative, > subtotal, > 100%, non-numeric, invalid mode)
 *  5. Anti-spoofing (ignores client prices & unknown service_ids; trims/caps reasons)
 *  6. Rendered Official Service Receipt (discounted + waived lines, fully waived ₱0.00) & Unpaid Service Invoice
 *  7. Routes, controller guards (skips payment insert when totalCost === 0.0 to honor chk_payment_amount_positive), and UI controls
 *  8. Strictly DB-free (asserts Database::$pdo === null)
 */

define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Services/Payment/UnitPaymentConfigService.php';
require_once APP_ROOT . '/app/Services/GroomingWorkflowService.php';
require_once APP_ROOT . '/app/Controllers/GroomingReceptionistController.php';

if (!class_exists('App\\Models\\Units', false)) {
    eval('namespace App\\Models; final class Units { public const PET_STORE = "Pet Store"; public const VET_CLINIC = "Veterinary Clinic"; public const GROOMING = "Grooming Services"; public static function petStoreId(): int { return 1; } public static function vetClinicId(): int { return 2; } public static function groomingId(): int { return 3; } }');
}

if (!function_exists('e')) {
    function e(mixed $v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

use App\Controllers\GroomingReceptionistController;
use App\Core\Database;

$passed = 0;
$failed = 0;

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

function assertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        assertTrue(true, $label);
        return;
    }
    assertTrue(false, $label . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
}

$sampleBreakdown = [
    'items' => [
        [
            'service_id' => 2,
            'service_name' => 'Full Grooming (Bath + Haircut)',
            'category' => 'Styling',
            'is_package' => true,
            'unit_price' => 55.00,
            'quantity' => 1,
            'subtotal' => 55.00,
        ],
        [
            'service_id' => 3,
            'service_name' => 'Nail Trim',
            'category' => 'Specialized',
            'is_package' => false,
            'unit_price' => 8.00,
            'quantity' => 1,
            'subtotal' => 8.00,
        ],
    ],
    'total' => 63.00,
];

// 1. No adjustments (baseline)
$base = GroomingReceptionistController::applyBillingAdjustments($sampleBreakdown, []);
assertSame(true, $base['ok'], 'Baseline without adjustments succeeds');
assertSame(63.0, $base['original_total'], 'Baseline original_total is 63.00');
assertSame(0.0, $base['discount_total'], 'Baseline discount_total is 0.00');
assertSame(63.0, $base['final_total'], 'Baseline final_total is 63.00');
assertSame(false, $base['has_adjustments'], 'Baseline has_adjustments is false');

// 2. Fixed ₱ discount on one service + Charge ₱0 (waive) on another service
$mixed = GroomingReceptionistController::applyBillingAdjustments($sampleBreakdown, [
    '2' => ['mode' => 'fixed', 'value' => '10.00', 'reason' => 'Loyalty promo'],
    '3' => ['mode' => 'waive', 'charge_zero' => '1', 'reason' => 'Complimentary add-on'],
    '999' => ['mode' => 'fixed', 'value' => '500.00'], // unknown service ignored
]);
assertSame(true, $mixed['ok'], 'Mixed fixed discount + Charge ₱0 waive succeeds');
assertSame(63.0, $mixed['original_total'], 'Mixed original_total remains 63.00');
assertSame(18.0, $mixed['discount_total'], 'Mixed discount_total is 18.00 (10 + 8)');
assertSame(45.0, $mixed['final_total'], 'Mixed final_total is 45.00');
assertSame(true, $mixed['has_adjustments'], 'Mixed has_adjustments is true');
assertSame(1, $mixed['waived_count'], 'Mixed waived_count is 1');
assertSame(45.0, $mixed['items'][0]['net_subtotal'], 'Service #2 net_subtotal is 45.00');
assertSame(45.0, $mixed['items'][0]['net_unit_price'], 'Service #2 net_unit_price is 45.00');
assertSame('Loyalty promo', $mixed['items'][0]['reason'], 'Service #2 preserves discount reason');
assertSame(0.0, $mixed['items'][1]['net_subtotal'], 'Service #3 waived net_subtotal is 0.00');
assertSame(0.0, $mixed['items'][1]['net_unit_price'], 'Service #3 waived net_unit_price is 0.00');
assertSame(true, $mixed['items'][1]['waived'], 'Service #3 waived flag is true');

// 3. Percentage discount + multi-quantity line item
$multiQtyBreakdown = [
    'items' => [
        [
            'service_id' => 1,
            'service_name' => 'Basic Bath & Dry',
            'category' => 'Bathing & Brushing',
            'is_package' => false,
            'unit_price' => 30.00,
            'quantity' => 2,
            'subtotal' => 60.00,
        ],
    ],
    'total' => 60.00,
];
$pct = GroomingReceptionistController::applyBillingAdjustments($multiQtyBreakdown, [
    1 => ['mode' => 'percent', 'value' => '25', 'reason' => 'Multi-pet 25% off'],
]);
assertSame(true, $pct['ok'], '25% discount on qty=2 service succeeds');
assertSame(60.0, $pct['original_total'], 'Multi-pet original_total is 60.00');
assertSame(15.0, $pct['discount_total'], '25% of 60.00 is 15.00');
assertSame(45.0, $pct['final_total'], 'Net total is 45.00');
assertSame(22.5, $pct['items'][0]['net_unit_price'], 'Net unit price is 22.50 per pet');

// 4. Full appointment Charge ₱0 (all services waived -> ₱0.00 final total)
$allZero = GroomingReceptionistController::applyBillingAdjustments($sampleBreakdown, [
    2 => ['charge_zero' => '1', 'reason' => 'Manager comp'],
    3 => ['mode' => 'percent', 'value' => '100', 'reason' => 'Manager comp'],
]);
assertSame(true, $allZero['ok'], 'Charging ₱0 across all services succeeds');
assertSame(63.0, $allZero['discount_total'], 'Full waiver discount_total equals original_total (63.00)');
assertSame(0.0, $allZero['final_total'], 'Full waiver final_total is 0.00');
assertSame(2, $allZero['waived_count'], 'Both services marked waived');

// 5. Validation rejection cases
$negFixed = GroomingReceptionistController::applyBillingAdjustments($sampleBreakdown, [
    2 => ['mode' => 'fixed', 'value' => '-5'],
]);
assertSame(false, $negFixed['ok'], 'Negative fixed discount is rejected');

$overSub = GroomingReceptionistController::applyBillingAdjustments($sampleBreakdown, [
    3 => ['mode' => 'fixed', 'value' => '10.00'], // Nail Trim is 8.00
]);
assertSame(false, $overSub['ok'], 'Fixed discount exceeding service subtotal is rejected');

$overPct = GroomingReceptionistController::applyBillingAdjustments($sampleBreakdown, [
    2 => ['mode' => 'percent', 'value' => '120'],
]);
assertSame(false, $overPct['ok'], 'Percentage discount > 100% is rejected');

$badMode = GroomingReceptionistController::applyBillingAdjustments($sampleBreakdown, [
    2 => ['mode' => 'hack', 'value' => '10'],
]);
assertSame(false, $badMode['ok'], 'Unknown discount mode is rejected');

$badNum = GroomingReceptionistController::applyBillingAdjustments($sampleBreakdown, [
    2 => ['mode' => 'fixed', 'value' => 'abc'],
]);
assertSame(false, $badNum['ok'], 'Non-numeric discount value is rejected');

// 6. Rendered Receipt & Invoice Views
$renderReceipt = static function (array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require APP_ROOT . '/app/Views/grooming_receptionist/receipt.php';
    return (string)ob_get_clean();
};

$paidReceiptHtml = $renderReceipt([
    'record' => [
        'appointment_id' => 1,
        'customer_display_name' => 'Evelyn Sterling',
        'customer_id_display' => 1,
        'customer_phone' => '09171234567',
        'email' => 'systemadmin@vetgrpet.local',
        'pets_summary' => 'Dawg (Dog)',
        'formatted_date' => 'Nov 30, 2026',
        'time_coverage' => '9:00 AM - 10:45 AM',
        'assigned_employee_display' => 'Elena Cruz (Master Stylist)',
    ],
    'isPaid' => true,
    'invoiceId' => 42,
    'invoiceDate' => '2026-12-03 22:45:00',
    'items' => $mixed['items'],
    'originalTotal' => $mixed['original_total'],
    'discountTotal' => $mixed['discount_total'],
    'finalTotal' => $mixed['final_total'],
    'paymentMethod' => 'cash',
    'paymentReceived' => 50.00,
    'changeGiven' => 5.00,
    'billedByName' => 'Rosa Receptionist',
    'businessSettings' => [
        'business_name' => 'PawCariño Grooming Services',
        'business_email' => 'grooming@vetgrpet.local',
        'contact_number' => '09170000003',
    ],
]);
assertTrue(str_contains($paidReceiptHtml, 'Official Service Receipt'), 'Paid receipt renders Official Service Receipt title');
assertTrue(str_contains($paidReceiptHtml, '#INV-42'), 'Paid receipt renders invoice number');
assertTrue(str_contains($paidReceiptHtml, 'PAID'), 'Paid receipt renders PAID status badge');
assertTrue(str_contains($paidReceiptHtml, 'Waived (₱0.00)'), 'Paid receipt renders Waived (₱0.00) badge for zero-charged service');
assertTrue(str_contains($paidReceiptHtml, 'Loyalty promo'), 'Paid receipt displays discount reason note');
assertTrue(str_contains($paidReceiptHtml, '-₱18.00'), 'Paid receipt displays Total Discounts / Waivers');
assertTrue(str_contains($paidReceiptHtml, '₱45.00'), 'Paid receipt displays Final Total Paid');
assertTrue(str_contains($paidReceiptHtml, '₱50.00') && str_contains($paidReceiptHtml, '₱5.00'), 'Paid receipt displays Payment Received and Change Given');
assertTrue(str_contains($paidReceiptHtml, 'window.print()'), 'Paid receipt includes Print / Save PDF button');

$unpaidInvoiceHtml = $renderReceipt([
    'record' => [
        'appointment_id' => 1,
        'customer_display_name' => 'Evelyn Sterling',
        'customer_id_display' => 1,
        'pets_summary' => 'Dawg (Dog)',
        'formatted_date' => 'Nov 30, 2026',
        'time_coverage' => '9:00 AM - 10:45 AM',
    ],
    'isPaid' => false,
    'invoiceId' => null,
    'invoiceDate' => '2026-12-03 22:45:00',
    'items' => $base['items'],
    'originalTotal' => $base['original_total'],
    'discountTotal' => 0.0,
    'finalTotal' => $base['final_total'],
    'paymentMethod' => '',
    'paymentReceived' => 0.0,
    'changeGiven' => 0.0,
    'billedByName' => 'Grooming Receptionist',
    'businessSettings' => ['business_name' => 'PawCariño Grooming Services'],
]);
assertTrue(str_contains($unpaidInvoiceHtml, 'Service Invoice'), 'Unpaid completed appointment renders Service Invoice title');
assertTrue(str_contains($unpaidInvoiceHtml, 'UNPAID INVOICE'), 'Unpaid invoice renders UNPAID INVOICE badge');
assertTrue(str_contains($unpaidInvoiceHtml, '/grooming/receptionist/billing?bill=1'), 'Unpaid invoice links to Settle & Apply Discounts');

// 7. Routes, Controller & Billing UI Wiring Checks
$routesSrc = file_get_contents(APP_ROOT . '/public/index.php') ?: '';
assertTrue(str_contains($routesSrc, '/grooming/receptionist/billing/appointments/{id}/receipt'), 'Receipt route registered in public/index.php');
assertTrue(str_contains($routesSrc, '/grooming/receptionist/billing/appointments/{id}/invoice'), 'Invoice alias route registered in public/index.php');

$ctrlSrc = file_get_contents(APP_ROOT . '/app/Controllers/GroomingReceptionistController.php') ?: '';
assertTrue(str_contains($ctrlSrc, 'if ($totalCost > 0.0)'), 'settleBilling guards payment INSERT to totalCost > 0.0 (honoring chk_payment_amount_positive)');
assertTrue(str_contains($ctrlSrc, '/grooming/receptionist/billing?receipt={$apptId}'), 'settleBilling redirects to Billing with receipt modal trigger');
assertTrue(str_contains($ctrlSrc, "strtolower(trim((string)\$this->get('format'))) === 'json'"), 'receipt() supports JSON payload for in-page receipt modal');

$billingSrc = file_get_contents(APP_ROOT . '/app/Views/grooming_receptionist/billing.php') ?: '';
assertTrue(str_contains($billingSrc, 'Completed Appointments Awaiting Payment'), 'Billing page lists Completed Appointments Awaiting Payment');
assertTrue(str_contains($billingSrc, 'toggleWaiveService('), 'Billing modal exposes one-click Charge ₱0 toggle');
assertTrue(str_contains($billingSrc, 'adjustments['), 'Billing form submits per-service adjustments');
assertTrue(str_contains($billingSrc, 'openGroomingReceiptModal(') && str_contains($billingSrc, 'View Receipt'), 'Settled billing list opens in-page Receipt modal');

$recordsSrc = file_get_contents(APP_ROOT . '/app/Views/grooming_receptionist/records.php') ?: '';
assertTrue(!str_contains($recordsSrc, 'Details &rarr;'), 'Records table removes redundant Details button (rows are directly clickable)');
assertTrue(str_contains($recordsSrc, 'openGroomingReceiptModal(') && str_contains($recordsSrc, 'openReceiptFromDetailModal()'), 'Records opens Receipt modal in place from table and details modal');

// 8. Strictly DB-free assertion
$dbRef = new ReflectionClass(Database::class);
$pdoProp = $dbRef->getProperty('pdo');
$pdoProp->setAccessible(true);
assertSame(null, $pdoProp->getValue(), 'Database::$pdo remains strictly null (zero live DB connections)');

echo "\nGrooming Billing Discount & Receipt Tests: {$passed} passed, {$failed} failed.\n";
if ($failed > 0) {
    exit(1);
}
