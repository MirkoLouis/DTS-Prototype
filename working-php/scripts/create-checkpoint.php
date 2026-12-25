<?php

/**
 * Write a signed chain-head checkpoint now (console.php also does this every 24 hours).
 * Usage: php scripts/create-checkpoint.php [--accept-missing]
 *
 * A chain head that has disappeared from the database is kept in the new checkpoint, so it stays reported.
 * The documents concerned are listed. --accept-missing drops ALL of those heads once you know why they are gone, so run the
 * command without it first; it is recorded in the system audit log.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';
date_default_timezone_set('Asia/Manila');

try {
    $accept = in_array('--accept-missing', $argv, true);
    // Name every document, so they can be checked before all of them are accepted
    $path = (new \App\Modules\Integrity\Jobs\ChainCheckpointJob())->create($accept, function (array $documentIds) use ($accept): void {
        echo 'Documents with missing log entries: ' . count($documentIds) . ($accept ? ' (accepted now)' : '') . "\n"
            . '  ids: ' . implode(', ', $documentIds) . "\n";
    });
    echo "Checkpoint written: {$path}\n";
    echo "Copy it off this machine (USB, email, print) so it is independent of the database server.\n";
} catch (\Throwable $e) {
    echo "Checkpoint failed: " . $e->getMessage() . "\n";
    exit(1);
}
