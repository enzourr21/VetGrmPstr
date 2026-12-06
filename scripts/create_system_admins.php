<?php
declare(strict_types=1);

/**
 * RETIRED CLI helper.
 *
 * Unit-scoped SYSTEM_ADMINISTRATOR account_role assignments have been consolidated into the
 * single global System Administrator identity (user_account.is_super_admin = 1).
 * Use scripts/create_super_admin.php or the Global System Administrator portal instead.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

function provisionUnitSystemAdmins(PDO $pdo): array
{
    return [
        'RETIRED: Unit-scoped SYSTEM_ADMINISTRATOR role assignments are disabled. System Administrators are global identities (user_account.is_super_admin = 1).',
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    echo "RETIRED: Unit-scoped SYSTEM_ADMINISTRATOR provisioning is disabled.\n";
    echo "Use scripts/create_super_admin.php to provision a global System Administrator.\n";
    exit(0);
}

