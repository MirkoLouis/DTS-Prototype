<?php

/**
 * Last step of the Node seeders: record the database as sealed, seal the accounts and keys they wrote, and record that the
 * documents were replaced. From then on a missing seal counts as tampering, also on a new installation without documents.
 * Usage: php scripts/seeders/finish-seeding.php
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/vendor/autoload.php';
date_default_timezone_set(\App\Modules\Integrity\HashChainService::APP_TIMEZONE);

use App\Common\Config\Config;
use App\Modules\Integrity\AccountSealService;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\System\SystemAuditService;

SystemAuditService::recordOrFail(ChainCheckpointJob::SEEDED_EVENT, ['database' => (string) Config::get('database', 'dbname', '')]);
ChainSealService::sealExisting();
echo 'Accounts sealed: ' . AccountSealService::sealAll() . "\n";
