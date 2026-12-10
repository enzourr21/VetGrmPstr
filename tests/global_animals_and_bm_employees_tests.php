<?php
declare(strict_types=1);

/**
 * PawCariño — Global Changes Verification Suite:
 * 1. Animated Animals removed from all interfaces except guest customer landing page (`/`),
 *    while preserving `/pets` and pet records.
 * 2. Business Manager employee account creation (customer-to-employee conversion) and
 *    employee invitation link generation across all 3 business units with strict unit isolation.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/process_cleanup_helper.php';

use App\Core\Database;
use App\Services\EmployeeInvitationService;
use App\Services\ExistingCustomerEmployeeAssignmentService;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedTestDatabases = ['vetgrpet_test', 'vetgrpet_test_regression'];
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

final class GlobalTestHttpClient
{
    public array $cookies = [];
    private string $baseUrl;

    public function __construct(string $baseUrl)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function get(string $path): array
    {
        return $this->send('GET', $path, null);
    }

    public function post(string $path, array $data = []): array
    {
        return $this->send('POST', $path, http_build_query($data));
    }

    public function extractCsrf(string $html): string
    {
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        throw new RuntimeException('CSRF token not found.');
    }

    public function staffLogin(string $email, string $password): array
    {
        $this->cookies = [];
        $page = $this->get('/staff/login');
        $csrf = $this->extractCsrf($page['body']);
        return $this->post('/staff/login', [
            'csrf_token' => $csrf,
            'email' => $email,
            'password' => $password,
        ]);
    }

    public function customerLogin(string $email, string $password): array
    {
        $this->cookies = [];
        $page = $this->get('/login');
        $csrf = $this->extractCsrf($page['body']);
        return $this->post('/login', [
            'csrf_token' => $csrf,
            'identifier' => $email,
            'password' => $password,
        ]);
    }

    private function send(string $method, string $path, ?string $body): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);

        $headers = [];
        if ($this->cookies) {
            $parts = [];
            foreach ($this->cookies as $k => $v) {
                $parts[] = "{$k}={$v}";
            }
            $headers[] = 'Cookie: ' . implode('; ', $parts);
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if ($headers) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $rawHeaders = substr($raw, 0, $headerSize);
        $respBody = substr($raw, $headerSize);

        if (preg_match_all('/^Set-Cookie:\s*([^=]+)=([^;\r\n]+)/mi', $rawHeaders, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $this->cookies[trim($m[1])] = trim($m[2]);
            }
        }

        $decoded = json_decode($respBody, true);
        return [
            'status' => $status,
            'body' => $respBody,
            'json' => is_array($decoded) ? $decoded : null,
        ];
    }
}

function startBuiltInServer(int $port): array
{
    $phpBin = 'D:\\VETGRPETproj\\tools\\php83\\php.exe';
    if (!is_file($phpBin)) {
        $phpBin = PHP_BINARY;
    }
    $docRoot = dirname(__DIR__) . '/public';
    $router = $docRoot . '/index.php';
    $cmd = sprintf('"%s" -S 127.0.0.1:%d -t "%s" "%s"', $phpBin, $port, $docRoot, $router);
    $spec = [
        0 => ['file', 'NUL', 'r'],
        1 => ['file', 'NUL', 'w'],
        2 => ['file', 'NUL', 'w'],
    ];
    $proc = proc_open($cmd, $spec, $pipes, dirname(__DIR__));
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to start built-in PHP server.');
    }

    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($fp)) {
            fclose($fp);
            return [$proc, $pipes];
        }
        usleep(100_000);
    }
    safelyTerminateAndClose($proc, $pipes, 1.0);
    throw new RuntimeException("Built-in server did not become ready on port {$port}.");
}

$port = 18099;
[$serverProc, $serverPipes] = startBuiltInServer($port);
$baseUrl = "http://127.0.0.1:{$port}";
$suffix = bin2hex(random_bytes(4));
$pwPlain = 'GlobalTest!2026';
$pwHash = password_hash($pwPlain, PASSWORD_BCRYPT);

$cleanup = [
    'invitations' => [],
    'employees' => [],
    'customers' => [],
    'users' => [],
];

try {
    echo "====================================================================\n";
    echo "GLOBAL CHANGES VERIFICATION SUITE (DB: {$dbName})\n";
    echo "====================================================================\n";

    $bmRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'BUSINESS_MANAGER' LIMIT 1")->fetchColumn();
    $recRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'RECEPTIONIST' LIMIT 1")->fetchColumn();

    $createBm = static function (int $unitId, string $tag) use ($pdo, $suffix, $pwHash, $bmRoleId, &$cleanup): array {
        $email = "bm_u{$unitId}_{$tag}_{$suffix}@test.local";
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, email_verified_at) VALUES (?, ?, 'active', NOW())")
            ->execute([$email, $pwHash]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;

        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, 'Boss', ?, 'Business Manager', 'active')")
            ->execute([$uid, $unitId, "Unit{$unitId}"]);
        $empId = (int)$pdo->lastInsertId();
        $cleanup['employees'][] = $empId;

        $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")
            ->execute([$uid, $bmRoleId, $unitId]);

        return [$uid, $empId, $email];
    };

    $createCustomer = static function (string $tag, string $first, string $last) use ($pdo, $suffix, $pwHash, &$cleanup): array {
        $email = "elig_{$tag}_{$suffix}@test.local";
        $uname = "elig_{$tag}_{$suffix}";
        $pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute([$email, $uname, $pwHash]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;

        $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, ?, ?, '09171234567', 'active')")
            ->execute([$uid, $first, $last]);
        $custId = (int)$pdo->lastInsertId();
        $cleanup['customers'][] = $custId;

        return [$uid, $custId, $email];
    };

    [$bm1Uid, $bm1EmpId, $bm1Email] = $createBm(1, 'ps');
    [$bm2Uid, $bm2EmpId, $bm2Email] = $createBm(2, 'vc');
    [$bm3Uid, $bm3EmpId, $bm3Email] = $createBm(3, 'gs');

    // Create a receptionist (non-BM) to verify 403 enforcement
    $recEmail = "rec_only_{$suffix}@test.local";
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, email_verified_at) VALUES (?, ?, 'active', NOW())")
        ->execute([$recEmail, $pwHash]);
    $recUid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $recUid;
    $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, 1, 'Rec', 'Only', 'Receptionist', 'active')")
        ->execute([$recUid]);
    $cleanup['employees'][] = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 1)")
        ->execute([$recUid, $recRoleId]);

    [$cust1Uid, $cust1Id, $cust1Email] = $createCustomer('u1', 'Mina', "CustOne{$suffix}");
    [$cust2Uid, $cust2Id, $cust2Email] = $createCustomer('u2', 'Noah', "CustTwo{$suffix}");
    [$cust3Uid, $cust3Id, $cust3Email] = $createCustomer('u3', 'Lia', "CustThree{$suffix}");

    // 1. Animated Animals checks
    $guestClient = new GlobalTestHttpClient($baseUrl);
    $landing = $guestClient->get('/');
    check('Guest landing page (/) returns 200 and keeps Animated Animals (scenic rails)', $landing['status'] === 200 && str_contains($landing['body'], 'data-scenic-rail="left"'));

    $guestProducts = $guestClient->get('/products');
    check('Guest /products removes Animated Animals (no scenic rails)', $guestProducts['status'] === 200 && !str_contains($guestProducts['body'], 'data-scenic-rail'));

    $custClient = new GlobalTestHttpClient($baseUrl);
    $custClient->customerLogin($cust1Email, $pwPlain);
    $custProducts = $custClient->get('/products');
    check('Signed-in customer /products removes Animated Animals', $custProducts['status'] === 200 && !str_contains($custProducts['body'], 'data-scenic-rail'));
    $custPets = $custClient->get('/pets');
    check('Signed-in customer /pets (My Pets) remains accessible and removes Animated Animals', $custPets['status'] === 200 && !str_contains($custPets['body'], 'data-scenic-rail'));

    // 2. Business Manager Employee Management across ALL 3 Business Units
    $unitConfigs = [
        [1, $bm1Email, $cust1Uid, $cust1Email, 'Receptionist', 'RECEPTIONIST', "inv_u1_{$suffix}@test.local"],
        [2, $bm2Email, $cust2Uid, $cust2Email, 'Receptionist', 'RECEPTIONIST', "inv_u2_{$suffix}@test.local"],
        [3, $bm3Email, $cust3Uid, $cust3Email, 'Receptionist', 'RECEPTIONIST', "inv_u3_{$suffix}@test.local"],
    ];

    foreach ($unitConfigs as [$uId, $bmEmail, $targetCustUid, $targetCustEmail, $posName, $roleName, $invEmail]) {
        $bmClient = new GlobalTestHttpClient($baseUrl);
        $bmClient->staffLogin($bmEmail, $pwPlain);

        $empPage = $bmClient->get('/manager/employees');
        check("Unit {$uId} BM /manager/employees returns 200 with + Add Employee modal and NO Animated Animals",
            $empPage['status'] === 200
            && str_contains($empPage['body'], 'data-modal-open="add-employee-modal"')
            && str_contains($empPage['body'], 'id="add-employee-modal"')
            && !str_contains($empPage['body'], 'data-scenic-rail')
        );

        // Eligible customer lookup
        $lookup = $bmClient->get('/manager/employees/eligible-customers?q=' . urlencode($targetCustEmail));
        check("Unit {$uId} BM eligible-customers lookup returns target customer",
            $lookup['status'] === 200
            && !empty($lookup['json']['ok'])
            && count($lookup['json']['customers'] ?? []) >= 1
            && (int)$lookup['json']['customers'][0]['user_account_id'] === $targetCustUid
        );

        // Direct customer-to-employee assignment
        $csrf = $bmClient->extractCsrf($empPage['body']);
        $assignResp = $bmClient->post('/manager/employees/assign-existing', [
            'csrf_token' => $csrf,
            'business_unit_id' => $uId,
            'user_account_id' => $targetCustUid,
            'position' => $posName,
            'roles' => [$roleName],
        ]);
        check("Unit {$uId} BM direct customer-to-employee assignment succeeds (302)", $assignResp['status'] === 302);
        $assignedEmpId = (int)$pdo->query("SELECT employee_id FROM employee WHERE user_account_id = {$targetCustUid} AND business_unit_id = {$uId} LIMIT 1")->fetchColumn();
        check("Unit {$uId} employee row created for converted customer", $assignedEmpId > 0);
        if ($assignedEmpId > 0) {
            $cleanup['employees'][] = $assignedEmpId;
        }

        // Generate employee invitation link
        $empPage2 = $bmClient->get('/manager/employees');
        $csrf2 = $bmClient->extractCsrf($empPage2['body']);
        $invResp = $bmClient->post('/manager/employees', [
            'csrf_token' => $csrf2,
            'business_unit_id' => $uId,
            'full_name' => "Invited Staff{$uId}",
            'email' => $invEmail,
            'position' => $posName,
            'roles' => [$roleName],
        ]);
        check("Unit {$uId} BM employee invitation creation succeeds (302)", $invResp['status'] === 302);
        $invId = (int)$pdo->query("SELECT invitation_id FROM employee_invitation WHERE invited_email = " . $pdo->quote($invEmail) . " AND business_unit_id = {$uId} ORDER BY invitation_id DESC LIMIT 1")->fetchColumn();
        check("Unit {$uId} employee_invitation row created", $invId > 0);
        if ($invId > 0) {
            $cleanup['invitations'][] = $invId;
        }
    }

    // 3. Cross-unit isolation: Unit 1 BM cannot create invitation in Unit 2
    $svc = new EmployeeInvitationService($pdo);
    $crossUnitInv = $svc->createInvitationForUnit($bm1Uid, 2, [
        'full_name' => 'Cross Unit Blocked',
        'email' => "cross_{$suffix}@test.local",
        'business_unit_id' => 2,
        'position' => 'Veterinary Receptionist',
        'roles' => ['RECEPTIONIST'],
        'is_invitation' => true,
    ]);
    check('Cross-unit BM invitation creation is strictly forbidden (403)', !$crossUnitInv['ok'] && (int)($crossUnitInv['status'] ?? 0) === 403);

    $assignSvc = new ExistingCustomerEmployeeAssignmentService($pdo);
    $crossUnitSearch = $assignSvc->searchEligibleCustomers($bm1Uid, 2, 'test');
    check('Cross-unit BM eligible-customer lookup is strictly forbidden (403)', !$crossUnitSearch['ok'] && (int)($crossUnitSearch['status'] ?? 0) === 403);

    // 4. Non-BM (Receptionist) is forbidden from creating invitation or assigning customer
    $recInv = $svc->createInvitationForUnit($recUid, 1, [
        'full_name' => 'Rec Blocked',
        'email' => "rec_blk_{$suffix}@test.local",
        'business_unit_id' => 1,
        'position' => 'Receptionist',
        'roles' => ['RECEPTIONIST'],
        'is_invitation' => true,
    ]);
    check('Receptionist is forbidden (403) from creating employee invitations', !$recInv['ok'] && (int)($recInv['status'] ?? 0) === 403);
} finally {
    safelyTerminateAndClose($serverProc, $serverPipes, 1.0);

    try {
        if ($cleanup['invitations']) {
            $iPh = implode(',', array_map('intval', $cleanup['invitations']));
            $pdo->exec("DELETE FROM employee_invitation_role WHERE invitation_id IN ({$iPh})");
            $pdo->exec("DELETE FROM employee_invitation WHERE invitation_id IN ({$iPh})");
        }
        if ($cleanup['users']) {
            $uPh = implode(',', array_map('intval', $cleanup['users']));
            $pdo->exec("DELETE FROM audit_log WHERE actor_user_id IN ({$uPh})");
            $pdo->exec("DELETE FROM audit_log WHERE target_type = 'user_account' AND target_id IN ({$uPh})");
        }
        if ($cleanup['employees']) {
            $ePh = implode(',', array_map('intval', $cleanup['employees']));
            $pdo->exec("DELETE FROM audit_log WHERE target_type = 'employee' AND target_id IN ({$ePh})");
            $pdo->exec("DELETE FROM employee WHERE employee_id IN ({$ePh})");
        }
        if ($cleanup['customers']) {
            $cPh = implode(',', array_map('intval', $cleanup['customers']));
            $pdo->exec("DELETE FROM customer WHERE customer_id IN ({$cPh})");
        }
        if ($cleanup['users']) {
            $uPh = implode(',', array_map('intval', $cleanup['users']));
            $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$uPh})");
            $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$uPh})");
        }
    } catch (Throwable $cleanupEx) {
        fwrite(STDERR, "Cleanup warning: {$cleanupEx->getMessage()}\n");
    }
}

echo "====================================================================\n";
echo "SUMMARY: {$passed} passed, {$failed} failed\n";
echo "====================================================================\n";
exit($failed > 0 ? 1 : 0);
