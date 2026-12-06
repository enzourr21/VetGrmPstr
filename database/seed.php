<?php
/** Runs database/seeders/{roles,permissions,sample_data}.sql in order, plus controlled initial admin provisioning. Idempotent. Usage: php database/seed.php */
require_once dirname(__DIR__) . '/config/database.php';

foreach (['roles', 'permissions', 'sample_data'] as $name) {
    $sql = preg_replace('/^\s*--.*$/m', '', str_replace("\r\n", "\n", file_get_contents(__DIR__ . "/seeders/$name.sql")));
    $n = 0;
    foreach (array_filter(array_map('trim', explode(";\n", $sql . "\n"))) as $stmt) {
        $pdo->exec($stmt);
        $n++;
    }
    echo "SEED $name ($n statements)\n";
}

require_once dirname(__DIR__) . '/scripts/create_super_admin.php';

$sa = provisionSystemAdmin($pdo, 'systemadmin@vetgrpet.local', 'Evelyn', 'Sterling', 'systemadmin', getenv('SYSTEM_ADMIN_PASSWORD') ?: (getenv('SUPER_ADMIN_PASSWORD') ?: 'SystemAdmin!2026'));
echo 'ADMIN ' . $sa['message'] . "\n";

require_once __DIR__ . '/seed_vet_appointments.php';
seedVetSampleAppointments($pdo);

echo "Done.\n";
