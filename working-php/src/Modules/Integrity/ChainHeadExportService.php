<?php

namespace App\Modules\Integrity;

use App\Common\Config\Config;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\System\BackupService;
use App\Modules\System\SystemAuditService;

/**
 * Builds the chain-head export: a zip that proves every document's current head on another machine, without the app.
 *
 * The zip holds a fresh signed checkpoint (the same file the daily job writes), the system public key that verifies
 * it, a copy of the system audit log and a README with the offline check. Kept off the server, an export reveals a
 * later deletion or rollback of log entries even by someone who holds the integrity key.
 */
class ChainHeadExportService
{
    // Audit log event of an export
    public const EVENT = 'chain_heads_exported';

    /**
     * Write a fresh checkpoint, record the export, and pack the zip into a temporary file the caller must delete.
     *
     * @return array{path: string, download_name: string}
     * @throws \RuntimeException when the zip cannot be written
     */
    public static function export(int $userId): array
    {
        $checkpointPath = (new ChainCheckpointJob())->create();
        $checkpointName = basename($checkpointPath);
        $checkpointBytes = (string) file_get_contents($checkpointPath);
        $checkpoint = json_decode($checkpointBytes, true);

        // Recorded before the zip is built, so the exported audit log contains this export too
        SystemAuditService::record(self::EVENT, [
            'user_id' => $userId,
            'checkpoint' => $checkpointName,
            'document_count' => (int) $checkpoint['document_count'],
            'root' => (string) $checkpoint['root'],
        ]);

        $stamp = substr($checkpointName, strlen('checkpoint-'), -strlen('.json'));
        $zipPath = BackupService::temporaryRoot() . '/chain-heads-' . bin2hex(random_bytes(8)) . '.zip';
        self::writeZip($zipPath, [
            $checkpointName => $checkpointBytes,
            'system-public-key.txt' => (string) Config::get('app', 'system_signing_public', '') . "\n",
            'system-audit.log' => is_file(SystemAuditService::path()) ? (string) file_get_contents(SystemAuditService::path()) : '',
            'README.txt' => self::readme($checkpointName),
        ]);

        return ['path' => $zipPath, 'download_name' => "chain-heads-{$stamp}.zip"];
    }

    /**
     * Write the given name => bytes entries into a new zip, removing a partial file on failure.
     */
    private static function writeZip(string $zipPath, array $entries): void
    {
        // ZipArchive only writes on close(), so an unwritable folder is refused up front instead of failing late
        $zip = new \ZipArchive();
        if (!is_writable(dirname($zipPath)) || $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The chain-head export could not be written.');
        }

        $added = true;
        foreach ($entries as $name => $bytes) {
            $added = $added && $zip->addFromString($name, $bytes);
        }
        // Always close the archive: a failed add discards the pending entries first, so close() writes nothing partial
        if (!$added) {
            $zip->unchangeAll();
        }
        $closed = $zip->close();

        if (!$added || !$closed || !is_file($zipPath)) {
            @unlink($zipPath);
            throw new \RuntimeException('The chain-head export could not be written.');
        }
    }

    /**
     * The README: what each file is and how to check the checkpoint on another machine.
     */
    private static function readme(string $checkpointName): string
    {
        return <<<TEXT
            Chain-head export: DepEd Iligan Document Tracking System
            ==========================================================

            Keep this zip away from the server (USB drive, another computer, printed copy).

            Files
            -----
            {$checkpointName}
                A signed checkpoint: the newest log hash ("head") of every document's chain at created_at.
                Fields: created_at, document_count, root, signature, heads ({"<document id>": "<head hash>", ...}).
            system-public-key.txt
                The server's Ed25519 public key (base64) that verifies the signature.
            system-audit.log
                Copy of the system audit log (sealing, restores, credential resets, exports), one JSON line per event.

            How the checkpoint is built
            ---------------------------
            root      = sha256 over the "heads" object written compactly: no spaces, keys in file order,
                        slashes and Unicode not escaped (PHP: json_encode(\$heads, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)).
            signature = Ed25519 signature of the text  checkpoint|<created_at>|<root>

            Check it (PHP 8 with the sodium extension, run in this folder)
            --------------------------------------------------------------
            php -r '
            \$c = json_decode(file_get_contents("{$checkpointName}"), true);
            \$root = hash("sha256", json_encode(\$c["heads"], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            echo \$root === \$c["root"] ? "root OK\n" : "root MISMATCH\n";
            \$key = base64_decode(trim(file_get_contents("system-public-key.txt")));
            \$ok = sodium_crypto_sign_verify_detached(base64_decode(\$c["signature"]), "checkpoint|" . \$c["created_at"] . "|" . \$c["root"], \$key);
            echo \$ok ? "signature OK\n" : "signature INVALID\n";
            '

            Compare with a later export
            ---------------------------
            Every head in this file must still exist somewhere in that document's chain in any later export or
            database. A head that is gone means log entries were deleted or rolled back. Restoring an older backup
            also rolls heads back; the system audit log records each restore as "backup_restored".
            TEXT;
    }
}
