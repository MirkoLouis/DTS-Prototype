<?php

/**
 * Write a signed chain-head checkpoint now (console.php also does this every 24 hours).
 * Usage: php scripts/create-checkpoint.php [--accept-missing]
 *
 * A chain head that has disappeared from the database is kept in the new checkpoint, so it stays reported.
 * --accept-missing drops those heads once you know why they are gone; it is recorded in the system audit log.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';
date_default_timezone_set('Asia/Manila');

try {
    $path = (new \App\Modules\Integrity\Jobs\ChainCheckpointJob())->create(in_array('--accept-missing', $argv, true));
    echo "Checkpoint written: {$path}\n";
    echo "Copy it off this machine (USB, email, print) so it is independent of the database server.\n";
} catch (\Throwable $e) {
    echo "Checkpoint failed: " . $e->getMessage() . "\n";
    exit(1);
}
