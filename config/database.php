<?php

$envPath = dirname(__DIR__) . '/.env';

if (!file_exists($envPath)) {
    throw new RuntimeException('.env file not found.');
}

$env = parse_ini_file($envPath, false, INI_SCANNER_RAW);

if ($env === false) {
    throw new RuntimeException('Unable to read .env file.');
}

$host = $env['DB_HOST'];
$port = $env['DB_PORT'];
$database = $env['DB_DATABASE'];
$username = $env['DB_USERNAME'];
$password = $env['DB_PASSWORD'];

$testDbOverrideRaw = getenv('PAWCARINO_TEST_DB');
$testDbOverride = $testDbOverrideRaw === false ? '' : trim((string)$testDbOverrideRaw);
if ($testDbOverride !== '') {
    $fileAppEnv = strtolower(trim((string)($env['APP_ENV'] ?? '')));
    $procAppEnvRaw = getenv('APP_ENV');
    $procAppEnv = $procAppEnvRaw === false ? '' : strtolower(trim((string)$procAppEnvRaw));
    $effectiveAppEnv = $procAppEnv !== '' ? $procAppEnv : ($fileAppEnv !== '' ? $fileAppEnv : 'local');
    if (
        in_array($effectiveAppEnv, ['production', 'prod'], true)
        || in_array($fileAppEnv, ['production', 'prod'], true)
    ) {
        throw new RuntimeException('Refusing PAWCARINO_TEST_DB override in production environment.');
    }

    $allowedTestDatabases = ['vetgrpet_test_regression', 'vetgrpet_test_phase2_mysql'];
    if (!in_array($testDbOverride, $allowedTestDatabases, true)) {
        throw new RuntimeException(
            "Refusing PAWCARINO_TEST_DB override '{$testDbOverride}': only allowlisted local test databases are permitted."
        );
    }

    $database = $testDbOverride;
}

try {
    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
    $pdo->exec("SET time_zone = '+00:00'");
} catch (PDOException $e) {
    throw new RuntimeException(
        'Database connection failed.',
        0,
        $e
    );
}