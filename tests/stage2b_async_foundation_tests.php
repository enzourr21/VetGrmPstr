<?php
declare(strict_types=1);

/**
 * PawCariño — Stage 2B Asynchronous Foundation DB-Free Unit & Contract Suite
 *
 * Usage: tools\php83\php.exe tests\stage2b_async_foundation_tests.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\AsyncContext;
use App\Core\Controller;
use App\Core\Pagination;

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

echo "====================================================================\n";
echo "STAGE 2B ASYNC FOUNDATION — DB-FREE UNIT & CONTRACT SUITE\n";
echo "====================================================================\n\n";

// 1. AsyncContext three-mode detection
check(
    'Default browser Accept header resolves to document mode',
    AsyncContext::mode(['HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']) === AsyncContext::MODE_DOCUMENT
        && !AsyncContext::expectsJsonError(['HTTP_ACCEPT' => 'text/html'])
);

check(
    'Bare X-Requested-With: XMLHttpRequest without X-PawCarino-Async or application/json stays in document mode',
    AsyncContext::mode([
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        'HTTP_ACCEPT' => '*/*',
    ]) === AsyncContext::MODE_DOCUMENT
);

check(
    'X-PawCarino-Async: partial resolves to partial mode and expectsJsonError() === true',
    AsyncContext::mode([
        'HTTP_X_PAWCARINO_ASYNC' => 'partial',
        'HTTP_X_PAWCARINO_TARGET' => 'manager-refunds-results',
        'HTTP_ACCEPT' => 'text/html',
    ]) === AsyncContext::MODE_PARTIAL
        && AsyncContext::expectsJsonError(['HTTP_X_PAWCARINO_ASYNC' => 'partial'])
);

check(
    'X-PawCarino-Async: json resolves to json mode',
    AsyncContext::mode(['HTTP_X_PAWCARINO_ASYNC' => 'json']) === AsyncContext::MODE_JSON
);

check(
    'Accept: application/json resolves to json mode',
    AsyncContext::mode(['HTTP_ACCEPT' => 'application/json, text/plain, */*']) === AsyncContext::MODE_JSON
);

// 2. Region validation & allowlist enforcement
check(
    'resolveAllowedRegion() accepts valid allowlisted region in partial mode',
    AsyncContext::resolveAllowedRegion(['manager-refunds-results'], [
        'HTTP_X_PAWCARINO_ASYNC' => 'partial',
        'HTTP_X_PAWCARINO_TARGET' => 'manager-refunds-results',
    ]) === 'manager-refunds-results'
);

check(
    'resolveAllowedRegion() rejects missing, malformed, traversal, or un-allowlisted targets',
    AsyncContext::resolveAllowedRegion(['manager-refunds-results'], [
        'HTTP_X_PAWCARINO_ASYNC' => 'partial',
        'HTTP_X_PAWCARINO_TARGET' => '../layout',
    ]) === null
        && AsyncContext::resolveAllowedRegion(['manager-refunds-results'], [
            'HTTP_X_PAWCARINO_ASYNC' => 'partial',
            'HTTP_X_PAWCARINO_TARGET' => '<script>',
        ]) === null
        && AsyncContext::resolveAllowedRegion(['manager-refunds-results'], [
            'HTTP_X_PAWCARINO_ASYNC' => 'partial',
            'HTTP_X_PAWCARINO_TARGET' => 'other-region',
        ]) === null
        && AsyncContext::resolveAllowedRegion(['manager-refunds-results'], [
            'HTTP_X_PAWCARINO_ASYNC' => 'partial',
        ]) === null
);

// 3. X-PawCarino-Current-Url parser security
check(
    'currentQueryParams() parses valid same-origin path+query matching prefix',
    AsyncContext::currentQueryParams('/manager', [
        'HTTP_X_PAWCARINO_CURRENT_URL' => '/manager/refunds?status=pending&sort=amount_desc&page=2',
    ]) === ['status' => 'pending', 'sort' => 'amount_desc', 'page' => '2']
);

check(
    'currentQueryParams() rejects external URLs, protocol-relative URLs, control chars, and mismatched prefixes',
    AsyncContext::currentQueryParams('/manager', [
        'HTTP_X_PAWCARINO_CURRENT_URL' => 'https://evil.example/manager/refunds?status=pending',
    ]) === []
        && AsyncContext::currentQueryParams('/manager', [
            'HTTP_X_PAWCARINO_CURRENT_URL' => '//evil.example/manager/refunds?status=pending',
        ]) === []
        && AsyncContext::currentQueryParams('/manager', [
            'HTTP_X_PAWCARINO_CURRENT_URL' => "/manager/refunds?status=pending\r\nX-Injected: 1",
        ]) === []
        && AsyncContext::currentQueryParams('/manager', [
            'HTTP_X_PAWCARINO_CURRENT_URL' => '/sysadmin/employees?page=2',
        ]) === []
);

// 4. PHP 8.3 Controller inheritance & visibility reflection check across all controllers
$controllerFiles = glob(dirname(__DIR__) . '/app/Controllers/*Controller.php') ?: [];
$reflectedCount = 0;
$reflectionError = '';
try {
    new ReflectionClass(Controller::class);
    foreach ($controllerFiles as $file) {
        $cls = 'App\\Controllers\\' . basename($file, '.php');
        $rc = new ReflectionClass($cls);
        if ($rc->isSubclassOf(Controller::class)) {
            $reflectedCount++;
        }
    }
} catch (Throwable $e) {
    $reflectionError = $e->getMessage();
}
check(
    'All controllers extend App\\Core\\Controller and compile cleanly under PHP 8.3 with zero visibility conflicts',
    $reflectionError === '' && $reflectedCount === count($controllerFiles) && $reflectedCount >= 20,
    "reflected={$reflectedCount}, files=" . count($controllerFiles) . ($reflectionError !== '' ? ", err={$reflectionError}" : '')
);

// 5. Pagination pure logic
$pgZero = Pagination::resolve(0, 1, 15);
check(
    'Pagination::resolve() handles total = 0 cleanly',
    $pgZero['total'] === 0 && $pgZero['page'] === 1 && $pgZero['pages'] === 1
        && $pgZero['range_start'] === 0 && $pgZero['range_end'] === 0
        && !$pgZero['has_prev'] && !$pgZero['has_next']
);

$pgExact = Pagination::resolve(30, 2, 15);
check(
    'Pagination::resolve() handles exact boundary multiples (30 items, page 2 of 2)',
    $pgExact['page'] === 2 && $pgExact['pages'] === 2 && $pgExact['offset'] === 15
        && $pgExact['range_start'] === 16 && $pgExact['range_end'] === 30
        && $pgExact['has_prev'] && !$pgExact['has_next']
);

$pgClamp = Pagination::resolve(18, 99, 15);
check(
    'Pagination::resolve() clamps out-of-range page down to totalPages',
    $pgClamp['page'] === 2 && $pgClamp['pages'] === 2 && $pgClamp['range_start'] === 16 && $pgClamp['range_end'] === 18
);

check(
    'Pagination::parsePage() sanitizes non-digit/negative inputs to 1',
    Pagination::parsePage('3') === 3
        && Pagination::parsePage('0') === 1
        && Pagination::parsePage('-5') === 1
        && Pagination::parsePage('abc') === 1
        && Pagination::parsePage(null) === 1
);

check(
    'Pagination::buildPageUrl() preserves filters and omits page param on Page 1',
    Pagination::buildPageUrl('/manager/refunds', ['status' => 'pending', 'q' => 'Alice', 'page' => '3'], 1) === '/manager/refunds?status=pending&q=Alice'
        && Pagination::buildPageUrl('/manager/refunds', ['status' => 'pending', 'q' => ''], 2) === '/manager/refunds?status=pending&page=2'
);

// 6. Shared pagination partial rendering
ob_start();
$pagination = Pagination::resolve(10, 1, 15);
$paginationBasePath = '/manager/refunds';
$paginationQuery = ['status' => 'pending'];
require dirname(__DIR__) . '/app/Views/partials/pagination.php';
$singlePageHtml = (string)ob_get_clean();
check('partials/pagination.php emits empty string when pages <= 1', trim($singlePageHtml) === '');

ob_start();
$pagination = Pagination::resolve(20, 1, 15);
$paginationBasePath = '/manager/refunds';
$paginationQuery = ['status' => 'pending'];
require dirname(__DIR__) . '/app/Views/partials/pagination.php';
$multiPageHtml = (string)ob_get_clean();
check(
    'partials/pagination.php emits accessible <nav> with <a href> and data-async-link when pages > 1',
    str_contains($multiPageHtml, 'pagination-centered')
        && str_contains($multiPageHtml, 'href="/manager/refunds?status=pending&amp;page=2"')
        && str_contains($multiPageHtml, 'data-async-link')
        && str_contains($multiPageHtml, 'Showing 1&ndash;15 of 20')
);

// 7. Early bootstrap exception handler isolation (subprocess tests — zero DB/Session required)
$phpBin = 'D:\\VETGRPETproj\\tools\\php83\\php.exe';
if (!is_file($phpBin)) {
    $phpBin = PHP_BINARY;
}
$rootDir = dirname(__DIR__);

$runExceptionProbe = static function (array $serverVars, int $exCode) use ($phpBin, $rootDir): string {
    $code = '<?php '
        . '$_SERVER = array_merge($_SERVER, ' . var_export($serverVars, true) . '); '
        . 'require ' . var_export($rootDir . '/app/bootstrap.php', true) . '; '
        . 'throw new RuntimeException("SECRET_SQL_PASSWORD_LEAK_CHECK", ' . $exCode . ');';
    $desc = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open('"' . $phpBin . '"', $desc, $pipes, $rootDir);
    if (!is_resource($proc)) {
        return '';
    }
    fwrite($pipes[0], $code);
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    return $stdout;
};

$jsonErrOut = $runExceptionProbe(['HTTP_X_PAWCARINO_ASYNC' => 'json'], 0);
$jsonErrDecoded = json_decode($jsonErrOut, true);
check(
    'Bootstrap exception handler returns safe JSON in json mode without leaking internal exception message',
    is_array($jsonErrDecoded)
        && ($jsonErrDecoded['ok'] ?? true) === false
        && ($jsonErrDecoded['code'] ?? '') === 'server_error'
        && !str_contains($jsonErrOut, 'SECRET_SQL_PASSWORD_LEAK_CHECK')
);

$partial503Out = $runExceptionProbe(['HTTP_X_PAWCARINO_ASYNC' => 'partial', 'HTTP_X_PAWCARINO_TARGET' => 'manager-refunds-results'], 503);
$partial503Decoded = json_decode($partial503Out, true);
check(
    'Bootstrap exception handler returns safe 503 JSON in partial mode without leaking internal details',
    is_array($partial503Decoded)
        && ($partial503Decoded['ok'] ?? true) === false
        && ($partial503Decoded['code'] ?? '') === 'service_unavailable'
        && !str_contains($partial503Out, 'SECRET_SQL_PASSWORD_LEAK_CHECK')
);

$docErrOut = $runExceptionProbe(['HTTP_ACCEPT' => 'text/html', 'REQUEST_URI' => '/manager/refunds'], 0);
check(
    'Bootstrap exception handler renders isolated HTML error page in document mode without leaking details',
    str_contains($docErrOut, '<!DOCTYPE html>')
        && str_contains($docErrOut, 'Something went wrong on our side.')
        && !str_contains($docErrOut, 'SECRET_SQL_PASSWORD_LEAK_CHECK')
);

echo "\n====================================================================\n";
echo "STAGE 2B DB-FREE RESULTS: {$passed} PASSED, {$failed} FAILED\n";
echo "====================================================================\n";
exit($failed === 0 ? 0 : 1);
