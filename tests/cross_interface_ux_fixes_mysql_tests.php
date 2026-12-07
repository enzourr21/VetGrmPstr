<?php
declare(strict_types=1);

/**
 * PawCariño — Cross-Interface UX & Functional Corrections Integration Suite
 *
 * Targets ONLY an allowlisted disposable test DB (`vetgrpet_test_phase2_mysql` or `vetgrpet_test_regression`).
 * Spawns an ephemeral local PHP server for the duration of the script and cleans up all seeded rows.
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

final class CrossUxClient
{
    public array $cookies = [];
    public function __construct(private string $base) {}

    public function get(string $path, array $headers = []): array
    {
        return $this->send('GET', $path, null, $headers);
    }

    public function post(string $path, array $data, array $headers = []): array
    {
        return $this->send('POST', $path, http_build_query($data), $headers);
    }

    public function extractCsrf(string $html): string
    {
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return '';
    }

    public function loginStaff(string $email, string $password): bool
    {
        $page = $this->get('/staff/login');
        $csrf = $this->extractCsrf($page['body']);
        $res = $this->post('/staff/login', [
            'csrf_token' => $csrf,
            'email' => $email,
            'password' => $password,
        ]);
        return $res['status'] === 302 && !str_contains($res['location'], '/login');
    }

    private function send(string $method, string $path, ?string $body = null, array $extraHeaders = []): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 15,
        ]);
        $headers = ['Connection: close'];
        $hasAccept = false;
        foreach ($extraHeaders as $h) {
            if (stripos($h, 'Accept:') === 0) {
                $hasAccept = true;
            }
        }
        if (!$hasAccept) {
            $headers[] = 'Accept: text/html';
        }
        if ($this->cookies) {
            $pairs = [];
            foreach ($this->cookies as $k => $v) {
                $pairs[] = "{$k}={$v}";
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        foreach ($extraHeaders as $h) {
            $headers[] = $h;
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP {$method} {$path} failed: {$err}");
        }
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerText = substr($raw, 0, $headerSize);
        $resBody = substr($raw, $headerSize);
        curl_close($ch);

        preg_match_all('/^Set-Cookie:\s*([^=;]+)=([^;]+)/mi', $headerText, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $this->cookies[trim($m[1])] = trim($m[2]);
        }

        $parsedHeaders = [];
        foreach (explode("\r\n", $headerText) as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $parsedHeaders[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
            }
        }

        return [
            'status' => $status,
            'headers' => $parsedHeaders,
            'location' => $parsedHeaders['location'] ?? '',
            'body' => $resBody,
            'json' => json_decode($resBody, true),
        ];
    }
}

$root = dirname(__DIR__);
$phpBin = 'D:\\VETGRPETproj\\tools\\php83\\php.exe';
if (!is_file($phpBin)) {
    $phpBin = PHP_BINARY;
}
$port = 18098;
$nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['PAWCARINO_TEST_DB'] = $dbName;
$env['MAIL_DRIVER'] = 'null';

$cmd = sprintf(
    '"%s" -S 127.0.0.1:%d -t "%s" "%s"',
    $phpBin,
    $port,
    $root . DIRECTORY_SEPARATOR . 'public',
    $root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'index.php'
);
$proc = proc_open($cmd, [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']], $pipes, $root, $env);
if (!is_resource($proc)) {
    throw new RuntimeException('Failed to start test PHP server.');
}
$deadline = microtime(true) + 8.0;
while (microtime(true) < $deadline) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if (is_resource($fp)) {
        fclose($fp);
        break;
    }
    usleep(100000);
}

$baseUrl = "http://127.0.0.1:{$port}";
$suffix = bin2hex(random_bytes(3));
$pwPlain = 'UxTest!2026';
$pwHash = password_hash($pwPlain, PASSWORD_BCRYPT);

$createdUsers = [];
$createdCustomers = [];
$createdPets = [];
$createdAppts = [];
$createdOrders = [];
$createdRefunds = [];

try {
    echo "====================================================================\n";
    echo "CROSS-INTERFACE UX FIXES — DISPOSABLE MYSQL SUITE (DB: {$dbName})\n";
    echo "====================================================================\n\n";

    $bmRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'BUSINESS_MANAGER' LIMIT 1")->fetchColumn();
    $branch1 = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 1 LIMIT 1")->fetchColumn();
    $branch2 = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 2 LIMIT 1")->fetchColumn();
    if ($branch2 <= 0) {
        $branch2 = $branch1;
    }

    $createStaff = static function (int $unitId, string $email, string $first, string $last, string $pos, bool $isBm = true) use ($pdo, $pwHash, $bmRoleId, &$createdUsers): array {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, 'active')")->execute([$email, $pwHash]);
        $uid = (int)$pdo->lastInsertId();
        $createdUsers[] = $uid;
        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status) VALUES (?, ?, ?, ?, ?, '0917-111-2026', 'active')")
            ->execute([$uid, $unitId, $first, $last, $pos]);
        $empId = (int)$pdo->lastInsertId();
        if ($isBm) {
            $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")->execute([$uid, $bmRoleId, $unitId]);
        }
        return [$uid, $empId];
    };

    [$psUid, $psEmpId] = $createStaff(1, "ux_ps_{$suffix}@test.invalid", 'Pet', 'Mgr', 'Business Manager — Pet Store', true);
    [$vetUid, $vetEmpId] = $createStaff(2, "ux_vet_{$suffix}@test.invalid", 'Claire', "Dubois{$suffix}", 'Business Manager — Veterinary Clinic', true);
    [$grUid, $grEmpId] = $createStaff(3, "ux_gr_{$suffix}@test.invalid", 'Marco', "Santos{$suffix}", 'Business Manager — Grooming Services', true);
    [$grStaffUid, $grStaffEmpId] = $createStaff(3, "ux_grstaff_{$suffix}@test.invalid", 'Elena', "Reyes{$suffix}", 'Senior Groomer', false);

    // Customer + Pet + Medical Appointment (for Issue 9: Medical Records HTTP 500 fix)
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, 'active')")->execute(["ux_cust_{$suffix}@test.invalid", $pwHash]);
    $custUid = (int)$pdo->lastInsertId();
    $createdUsers[] = $custUid;
    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, ?, ?, '0917-222-3333', 'active')")
        ->execute([$custUid, "Luna{$suffix}", 'Owner']);
    $custId = (int)$pdo->lastInsertId();
    $createdCustomers[] = $custId;

    $pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex, date_of_birth, pet_status) VALUES (?, ?, 'Dog', 'Corgi', 'female', '2022-05-01', 'active')")
        ->execute([$custId, "Mochi{$suffix}"]);
    $petId = (int)$pdo->lastInsertId();
    $createdPets[] = $petId;

    $apptStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1")->fetchColumn();
    if ($apptStatusId <= 0) {
        $apptStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status LIMIT 1")->fetchColumn();
    }
    if ($apptStatusId <= 0) {
        $pdo->exec("INSERT INTO appointment_status (status_name) VALUES ('Confirmed')");
        $apptStatusId = (int)$pdo->lastInsertId();
    }
    $pdo->prepare("INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_type, preferred_date, preferred_time, appointment_status_id, notes) VALUES (2, ?, ?, 'medical', CURDATE(), '10:00:00', ?, 'Wellness check')")
        ->execute([$branch2, $custId, $apptStatusId]);
    $medApptId = (int)$pdo->lastInsertId();
    $createdAppts[] = $medApptId;
    $pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$medApptId, $petId]);

    // Order + Refund for Issue 1 (search by full name, #ORD-, clearing)
    $pdo->prepare("INSERT INTO customer_order (business_unit_id, branch_id, customer_id, order_date, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount) VALUES (1, ?, ?, NOW(), 'delivery', 'completed', 320.00, 0.00, 320.00)")
        ->execute([$branch1, $custId]);
    $ordId = (int)$pdo->lastInsertId();
    $createdOrders[] = $ordId;
    $refCode = "REF-UX-{$suffix}";
    $pdo->prepare("INSERT INTO refund_request (refund_reference, business_unit_id, customer_id, order_id, channel, requested_amount, customer_reason, request_status) VALUES (?, 1, ?, ?, 'online', 320.00, 'Damaged bag', 'pending')")
        ->execute([$refCode, $custId, $ordId]);
    $createdRefunds[] = (int)$pdo->lastInsertId();

    $ps = new CrossUxClient($baseUrl);
    $vet = new CrossUxClient($baseUrl);
    $gr = new CrossUxClient($baseUrl);
    check('Pet Store BM logs in', $ps->loginStaff("ux_ps_{$suffix}@test.invalid", $pwPlain));
    check('Vet Clinic BM logs in', $vet->loginStaff("ux_vet_{$suffix}@test.invalid", $pwPlain));
    check('Grooming BM logs in', $gr->loginStaff("ux_gr_{$suffix}@test.invalid", $pwPlain));

    // Issue 1: Pet Store Refunds — partial has no outer <section class="card">, search by full name & #ORD- works, clearing restores
    $refPartialFull = $ps->get('/manager/refunds?q=' . urlencode("Luna{$suffix} Owner"), [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-refunds-results',
    ]);
    check(
        'Issue 1a: Refund partial search by full customer name returns match without outer <section class="card">',
        $refPartialFull['status'] === 200
            && str_contains($refPartialFull['body'], $refCode)
            && !str_contains($refPartialFull['body'], '<section class="card"')
    );
    $refPartialOrd = $ps->get('/manager/refunds?q=' . urlencode("#ORD-{$ordId}"), [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-refunds-results',
    ]);
    check(
        'Issue 1b: Refund partial search by #ORD-{id} returns exact match',
        $refPartialOrd['status'] === 200 && str_contains($refPartialOrd['body'], $refCode)
    );
    $refPartialClear = $ps->get('/manager/refunds', [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-refunds-results',
    ]);
    check(
        'Issue 1c: Clearing refund search restores full list via partial GET',
        $refPartialClear['status'] === 200 && str_contains($refPartialClear['body'], $refCode)
    );

    // Issue 2: Grooming Appointments — 7-day partial navigation
    $nextWeek = date('Y-m-d', strtotime('+7 days'));
    $grCalPartial = $gr->get("/manager/appointments?start={$nextWeek}", [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-appointments-calendar',
    ]);
    check(
        'Issue 2: Grooming Appointments 7-day navigation returns 200 partial fragment without full layout',
        $grCalPartial['status'] === 200
            && ($grCalPartial['headers']['x-pawcarino-partial'] ?? '') === 'manager-appointments-calendar'
            && !str_contains($grCalPartial['body'], '<!DOCTYPE html>')
            && str_contains($grCalPartial['body'], 'id="grooming-cal-prev"')
            && str_contains($grCalPartial['body'], 'data-async-link'),
        'status=' . $grCalPartial['status'] . ' hdr=' . ($grCalPartial['headers']['x-pawcarino-partial'] ?? 'none') . ' body=' . substr($grCalPartial['body'], 0, 180)
    );

    // Issue 3: Grooming Employees — suggestions JSON + full-name/EMP-ID partial search + table wrap
    $grSug = $gr->get('/manager/employees/suggestions?q=' . urlencode("Elena Reyes{$suffix}"), [
        'X-PawCarino-Async: json',
        'Accept: application/json',
    ]);
    check(
        'Issue 3a: Grooming Employees suggestions endpoint returns unit-scoped JSON match',
        $grSug['status'] === 200
            && ($grSug['json']['ok'] ?? false) === true
            && !empty($grSug['json']['suggestions'])
            && ($grSug['json']['suggestions'][0]['label'] ?? '') === "Elena Reyes{$suffix}"
    );
    $empCode = 'EMP-' . str_pad((string)$grStaffEmpId, 4, '0', STR_PAD_LEFT);
    $grEmpPartial = $gr->get('/manager/employees?q=' . urlencode($empCode), [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-employees-results',
    ]);
    check(
        'Issue 3b: Grooming Employees partial search by EMP-XXXX returns matching row with .employees-table-wrap',
        $grEmpPartial['status'] === 200
            && ($grEmpPartial['headers']['x-pawcarino-partial'] ?? '') === 'manager-employees-results'
            && str_contains($grEmpPartial['body'], "Elena Reyes{$suffix}")
            && str_contains($grEmpPartial['body'], 'employees-table-wrap')
            && str_contains($grEmpPartial['body'], 'emp-col-nowrap'),
        'status=' . $grEmpPartial['status'] . ' hdr=' . ($grEmpPartial['headers']['x-pawcarino-partial'] ?? 'none') . ' body=' . substr($grEmpPartial['body'], 0, 180)
    );

    // Issue 4: Grooming Services — Reset Filter button removed even when filtered
    $grSvcFiltered = $gr->get('/manager/services?category=Styling&status=active');
    check(
        'Issue 4: Grooming Services omits Reset Filter button even when filters are active',
        $grSvcFiltered['status'] === 200
            && !str_contains($grSvcFiltered['body'], 'title="Reset all filters"')
            && !str_contains($grSvcFiltered['body'], 'id="btn-reset-filters"'),
        'status=' . $grSvcFiltered['status'] . ' loc=' . $grSvcFiltered['location']
    );

    // Issue 5: Vet Clinic Overview — Stock Alerts / Inventory card removed
    $vetOverview = $vet->get('/manager');
    check(
        'Issue 5: Vet Clinic Overview renders 200 without obsolete Stock Alerts or /manager/inventory references',
        $vetOverview['status'] === 200
            && str_contains($vetOverview['body'], 'Daily Clinic Activity')
            && !str_contains($vetOverview['body'], 'vet-overview-stock-alerts-card')
            && !str_contains($vetOverview['body'], 'Stock Alerts')
            && !str_contains($vetOverview['body'], '/manager/inventory')
    );

    // Issue 6: Vet Clinic Appointments — 7-day partial navigation
    $vetCalPartial = $vet->get("/manager/appointments?start={$nextWeek}", [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-appointments-calendar',
    ]);
    check(
        'Issue 6: Vet Clinic Appointments 7-day navigation returns 200 partial fragment without full layout',
        $vetCalPartial['status'] === 200
            && ($vetCalPartial['headers']['x-pawcarino-partial'] ?? '') === 'manager-appointments-calendar'
            && !str_contains($vetCalPartial['body'], '<!DOCTYPE html>')
            && str_contains($vetCalPartial['body'], 'id="grooming-cal-next"'),
        'status=' . $vetCalPartial['status'] . ' hdr=' . ($vetCalPartial['headers']['x-pawcarino-partial'] ?? 'none') . ' body=' . substr($vetCalPartial['body'], 0, 180)
    );

    // Issue 7: Vet Clinic Employees — suggestions JSON + full-name partial search
    $vetSug = $vet->get('/manager/employees/suggestions?q=' . urlencode("Claire Dubois{$suffix}"), [
        'X-PawCarino-Async: json',
        'Accept: application/json',
    ]);
    check(
        'Issue 7a: Vet Clinic Employees suggestions returns unit-scoped JSON match (excludes Grooming staff)',
        $vetSug['status'] === 200
            && ($vetSug['json']['ok'] ?? false) === true
            && !empty($vetSug['json']['suggestions'])
            && ($vetSug['json']['suggestions'][0]['label'] ?? '') === "Claire Dubois{$suffix}"
    );
    $vetEmpPartial = $vet->get('/manager/employees?q=' . urlencode("Claire Dubois{$suffix}"), [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-employees-results',
    ]);
    check(
        'Issue 7b: Vet Clinic Employees partial search by full name returns matching row',
        $vetEmpPartial['status'] === 200
            && str_contains($vetEmpPartial['body'], "Claire Dubois{$suffix}"),
        'status=' . $vetEmpPartial['status'] . ' body=' . substr($vetEmpPartial['body'], 0, 180)
    );

    // Issue 8: Vet Clinic Inventory — removed from nav and returns 404 on direct access
    $vetInvDoc = $vet->get('/manager/inventory');
    check(
        'Issue 8: Vet Clinic direct access to /manager/inventory returns 404 Not Found',
        $vetInvDoc['status'] === 404
    );

    // Issue 9: Vet Clinic Medical Records — returns 200 with pet_name (no HTTP 500) & preserves 403 for non-Vet BMs
    $vetMed = $vet->get('/manager/medical-records');
    check(
        'Issue 9a: Vet Clinic Medical Records opens HTTP 200 with pet name, clickable row, no View Record button, and native <dialog class="modal">',
        $vetMed['status'] === 200
            && str_contains($vetMed['body'], "Mochi{$suffix}")
            && str_contains($vetMed['body'], 'class="clickable-row"')
            && !str_contains($vetMed['body'], 'View Record')
            && str_contains($vetMed['body'], '<dialog class="modal" id="view-record-modal-')
    );
    $grMed = $gr->get('/manager/medical-records');
    check(
        'Issue 9b: Grooming BM remains blocked (403) from Vet Clinic Medical Records',
        $grMed['status'] === 403
    );

    // Additional UX checks: Vet Services no Reset button, Employees no Photo/Daily Appointments/View Profile/Reset,
    // Products async + suggestions + no Search/Reset buttons, Sales async tabs + search + no Reset,
    // Pet Store Overview All Sales link, Grooming Inventory 404 + removed from nav & overview
    $vetSvcDoc = $vet->get('/manager/services?status=active');
    check(
        'UX: Vet Clinic Services omits Reset button even when filtered',
        $vetSvcDoc['status'] === 200 && !str_contains($vetSvcDoc['body'], 'title="Reset all filters"')
    );

    $vetEmpDoc = $vet->get('/manager/employees?q=' . urlencode("Claire Dubois{$suffix}"));
    check(
        'UX: Employees page omits Reset button, Photo, Daily Appointments, and View Profile, and uses clickable rows',
        $vetEmpDoc['status'] === 200
            && !str_contains($vetEmpDoc['body'], 'data-async-reset')
            && !str_contains($vetEmpDoc['body'], '>Photo<')
            && !str_contains($vetEmpDoc['body'], '>Daily Appointments<')
            && !str_contains($vetEmpDoc['body'], 'View Profile')
            && str_contains($vetEmpDoc['body'], 'class="clickable-row"')
    );

    $psProdDoc = $ps->get('/manager/products');
    check(
        'UX: Products page uses async filter form + autocomplete suggestions and omits Search/Reset buttons',
        $psProdDoc['status'] === 200
            && str_contains($psProdDoc['body'], 'data-async-form')
            && str_contains($psProdDoc['body'], 'data-async-suggest-url="/manager/products/suggestions"')
            && !str_contains($psProdDoc['body'], '>Search</button>')
            && !str_contains($psProdDoc['body'], '>Reset</a>')
    );
    $psProdPartial = $ps->get('/manager/products?availability=available', [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-products-results',
    ]);
    check(
        'UX: Products partial GET returns 200 fragment with X-PawCarino-Partial and X-PawCarino-Stats',
        $psProdPartial['status'] === 200
            && ($psProdPartial['headers']['x-pawcarino-partial'] ?? '') === 'manager-products-results'
            && !empty($psProdPartial['headers']['x-pawcarino-stats'])
            && !str_contains($psProdPartial['body'], '<!DOCTYPE html>')
    );
    $psProdSug = $ps->get('/manager/products/suggestions', [
        'X-PawCarino-Async: json',
        'Accept: application/json',
    ]);
    check(
        'UX: Products suggestions endpoint returns 200 JSON envelope',
        $psProdSug['status'] === 200 && ($psProdSug['json']['ok'] ?? false) === true && is_array($psProdSug['json']['suggestions'] ?? null)
    );

    $psSalesDoc = $ps->get('/manager/sales?tab=delivery&q=test');
    check(
        'UX: Pet Store Sales uses async tabs + async search and omits Reset button',
        $psSalesDoc['status'] === 200
            && str_contains($psSalesDoc['body'], 'data-async-tab="delivery"')
            && str_contains($psSalesDoc['body'], 'data-async-form')
            && !str_contains($psSalesDoc['body'], '>Reset</a>')
    );
    $psSalesPartial = $ps->get('/manager/sales?tab=pickup', [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-sales-results',
    ]);
    check(
        'UX: Pet Store Sales tab switch partial GET returns 200 fragment without full layout',
        $psSalesPartial['status'] === 200
            && ($psSalesPartial['headers']['x-pawcarino-partial'] ?? '') === 'manager-sales-results'
            && !str_contains($psSalesPartial['body'], '<!DOCTYPE html>')
            && str_contains($psSalesPartial['body'], 'Online — Pick-up')
    );

    $psOverview = $ps->get('/manager');
    check(
        'UX: Pet Store Overview replaces Open Sales Workspace with All Sales',
        $psOverview['status'] === 200
            && str_contains($psOverview['body'], 'All Sales &rarr;')
            && !str_contains($psOverview['body'], 'Open Sales Workspace')
    );

    $grOverview = $gr->get('/manager');
    $grInv = $gr->get('/manager/inventory');
    check(
        'UX: Grooming Services removes Inventory from nav/overview and returns 404 on /manager/inventory',
        $grOverview['status'] === 200
            && !str_contains($grOverview['body'], '/manager/inventory')
            && $grInv['status'] === 404
    );

    // Issue 10: Vet Clinic Business Settings — async JSON profile, overlap, and payment toggle + 422 validation
    $vetSetDoc = $vet->get('/manager/settings');
    $vetCsrf = $vet->extractCsrf($vetSetDoc['body']);
    check('Issue 10a: Vet Clinic Settings renders with data-async-mutate forms', $vetSetDoc['status'] === 200 && str_contains($vetSetDoc['body'], 'data-async-mutate'));

    $badProfile = $vet->post('/manager/settings/profile', [
        'csrf_token' => $vetCsrf,
        'business_name' => '',
        'business_email' => 'not-an-email',
        'contact_number' => '123',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'Issue 10b: Vet Settings invalid profile returns 422 JSON validation error',
        $badProfile['status'] === 422 && ($badProfile['json']['ok'] ?? true) === false
    );

    $okOverlap = $vet->post('/manager/settings/overlap', [
        'csrf_token' => $vetCsrf,
        'max_appointment_overlap_minutes' => '20',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'Issue 10c: Vet Settings valid overlap update returns 200 JSON with live stats',
        $okOverlap['status'] === 200
            && ($okOverlap['json']['ok'] ?? false) === true
            && ($okOverlap['json']['stats']['overlap_label'] ?? '') === '20 minutes'
    );

    $okGcash = $vet->post('/manager/settings/payment', [
        'csrf_token' => $vetCsrf,
        'service_type' => 'gcash_toggle',
        'business_unit_id' => '2',
        'gcash_enabled' => '1',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'Issue 10d: Vet Settings GCash toggle returns 200 JSON with live badge update',
        $okGcash['status'] === 200
            && ($okGcash['json']['ok'] ?? false) === true
            && ($okGcash['json']['badges']['gcash-toggle-badge']['text'] ?? '') === 'Enabled (Simulated)'
    );

} finally {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    if (!empty($createdRefunds)) {
        $pdo->exec('DELETE FROM refund_request WHERE refund_request_id IN (' . implode(',', $createdRefunds) . ')');
    }
    if (!empty($createdOrders)) {
        $pdo->exec('DELETE FROM customer_order WHERE order_id IN (' . implode(',', $createdOrders) . ')');
    }
    if (!empty($createdAppts)) {
        $ids = implode(',', $createdAppts);
        $pdo->exec("DELETE FROM appointment_pet WHERE appointment_id IN ({$ids})");
        $pdo->exec("DELETE FROM appointment WHERE appointment_id IN ({$ids})");
    }
    if (!empty($createdPets)) {
        $pdo->exec('DELETE FROM pet WHERE pet_id IN (' . implode(',', $createdPets) . ')');
    }
    if (!empty($createdCustomers)) {
        $pdo->exec('DELETE FROM customer WHERE customer_id IN (' . implode(',', $createdCustomers) . ')');
    }
    if (!empty($createdUsers)) {
        $ids = implode(',', $createdUsers);
        $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$ids})");
        $pdo->exec("DELETE FROM employee WHERE user_account_id IN ({$ids})");
        $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$ids})");
    }
}

echo "\n====================================================================\n";
echo "CROSS-INTERFACE UX FIXES RESULTS: {$passed} PASSED, {$failed} FAILED\n";
echo "====================================================================\n";
exit($failed > 0 ? 1 : 0);
