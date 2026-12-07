<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

require APP_ROOT . '/vendor/autoload.php';
require APP_ROOT . '/app/Core/Core.php';

spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

function e(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function money(mixed $v): string
{
    return '₱' . number_format((float)$v, 2);
}

function peso(mixed $v): string
{
    return money($v);
}

set_exception_handler(function (Throwable $t): void {
    $dir = APP_ROOT . '/storage/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($dir . '/app.log', '[' . date('c') . '] ' . get_class($t) . ': ' . $t->getMessage() . ' @ ' . $t->getFile() . ':' . $t->getLine() . "\n", FILE_APPEND);

    $httpCode = ((int)$t->getCode() === 503) ? 503 : 500;
    $safeMessage = $httpCode === 503
        ? 'This service is temporarily unavailable. Please try again shortly.'
        : 'Something went wrong on our side. Nothing was saved. Please try again.';

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (App\Core\AsyncContext::expectsJsonError()) {
        if (!headers_sent()) {
            http_response_code($httpCode);
            header('Content-Type: application/json; charset=UTF-8');
            App\Core\AsyncContext::sendNoStoreHeaders(false);
        }
        $payload = json_encode([
            'ok' => false,
            'code' => $httpCode === 503 ? 'service_unavailable' : 'server_error',
            'error' => $safeMessage,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo $payload !== false ? $payload : '{"ok":false,"code":"server_error","error":"Something went wrong on our side. Nothing was saved. Please try again."}';
        return;
    }

    if (!headers_sent()) {
        http_response_code($httpCode);
    }
    App\Core\Controller::renderStatic('errors/error', [
        'code' => $httpCode,
        'message' => $safeMessage,
        'isolateSessionChrome' => true,
    ]);
});

App\Core\Session::start();
