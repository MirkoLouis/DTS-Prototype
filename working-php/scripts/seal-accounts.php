<?php

/**
 * Seal the accounts and signing keys, and list the ones that were changed outside the system.
 *
 * Usage:
 *   php scripts/seal-accounts.php                                     seal every account once; later runs only list problems
 *   php scripts/seal-accounts.php --reseal=<username> --database=<name>   accept one account as it is now, after checking it
 *   php scripts/seal-accounts.php --all --database=<name>             accept every account as it is now (key rotation, seeding)
 *
 * Sealing trusts what the database holds, so look at the Users page first: every administrator listed there must be real.
 * Exit code 2 when an account or key fails its seal, 1 when the script refuses.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';
date_default_timezone_set(\App\Modules\Integrity\HashChainService::APP_TIMEZONE);

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Common\Security\IntegrityKey;
use App\Modules\Integrity\AccountSealService;
use App\Modules\System\SystemAuditService;

/**
 * Print the reason and stop without changing anything.
 */
function refuse(string $message): never
{
    fwrite(STDERR, "REFUSED: {$message} Nothing was changed.\n");
    exit(1);
}

$options = getopt('', ['all', 'reseal:', 'database:']);
$database = (string) Config::get('database', 'dbname', '');
if (!IntegrityKey::isConfigured()) {
    refuse(IntegrityKey::missingMessage());
}
if (isset($options['database']) && $options['database'] !== $database) {
    refuse("--database={$options['database']} is not the configured database ({$database}).");
}
if ((isset($options['all']) || isset($options['reseal'])) && !isset($options['database'])) {
    refuse("Accepting accounts as they are must be confirmed with --database={$database}.");
}

// One account, after somebody has checked it
if (isset($options['reseal'])) {
    $account = Database::getInstance()->query('SELECT id FROM users WHERE email = :email', [':email' => $options['reseal']])->fetch();
    if (!$account) {
        refuse("There is no account named {$options['reseal']}.");
    }
    AccountSealService::seal((int) $account['id']);
    SystemAuditService::recordOrFail('account_resealed', ['database' => $database, 'target_user_id' => (int) $account['id']]);
    echo "Sealed {$options['reseal']} as it is now.\n";
    exit(0);
}

// Every account: the first time, or when asked to
if (isset($options['all']) || !AccountSealService::isEnforced()) {
    try {
        echo 'Accounts sealed: ' . AccountSealService::sealAll() . "\n";
    } catch (\RuntimeException $e) {
        fwrite(STDERR, "FAILED: the sealing could not be recorded in the system audit log, so the seals are not enforced: {$e->getMessage()}\nFix that, then run this command again.\n");
        exit(1);
    }
}

// Whatever fails its seal is listed
$audit = AccountSealService::audit();
foreach ($audit['accounts'] as $username) {
    echo "CHANGED ACCOUNT {$username}: its role, department, status or credentials do not match its seal\n";
}
foreach ($audit['keys'] as $username) {
    echo "CHANGED KEY of {$username}: a signing-key period does not match its seal\n";
}
if ($audit['accounts'] === [] && $audit['keys'] === []) {
    echo "Done. Every account and signing key matches its seal.\n";
    exit(0);
}
echo "Check these accounts before accepting one with --reseal=<username> --database={$database}.\n";
exit(2);
