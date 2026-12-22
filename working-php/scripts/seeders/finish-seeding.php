<?php

/**
 * Last step of the Node seeders: seal the accounts and keys they wrote, and record that the documents were replaced.
 * Usage: php scripts/seeders/finish-seeding.php
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/vendor/autoload.php';
date_default_timezone_set(\App\Modules\Integrity\HashChainService::APP_TIMEZONE);

use App\Common\Config\Config;
use App\Modules\Integrity\AccountSealService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\System\SystemAuditService;

SystemAuditService::record(ChainCheckpointJob::SEEDED_EVENT, ['database' => (string) Config::get('database', 'dbname', '')]);
echo 'Accounts sealed: ' . AccountSealService::sealAll() . "\n";
