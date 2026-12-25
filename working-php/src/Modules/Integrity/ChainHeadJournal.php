<?php

namespace App\Modules\Integrity;

use App\Common\Config\Config;
use App\Common\Database\Database;

/**
 * The block hash of every log entry written since the last checkpoint, one JSON line each, in a file outside the database.
 *
 * It closes the gap between two daily checkpoints: an entry deleted (or a document row and its chain rolled back) before a
 * checkpoint saw it is still in the journal. ChainCheckpointJob compares it with the database and trims it after each checkpoint.
 */
class ChainHeadJournal
{
    // Entries written by this process and not in the file yet, as [document id, block hash]
    private static array $pending = [];

    /**
     * Path of the journal. The test suite keeps its own file in the .test folder.
     */
    public static function path(): string
    {
        return Config::isTesting() ? Config::testPath('logs/chain-heads.log') : BASE_PATH . '/storage/logs/chain-heads.log';
    }

    /**
     * Remember an entry that was just inserted; flush() writes it once its transaction is committed.
     */
    public static function add(int $documentId, string $hash): void
    {
        self::$pending[] = [$documentId, $hash];
    }

    /**
     * Append the remembered entries to the file. Call it after every commit that wrote a log entry.
     *
     * Entries that are not in the database were rolled back and are dropped. Never throws: the action is already
     * committed, so a failed write goes to the PHP error log and the entries are tried again at the next flush of this
     * process. An entry whose process ends first is only covered by the next checkpoint.
     */
    public static function flush(): void
    {
        $pending = self::$pending;
        self::$pending = [];
        if ($pending === []) {
            return;
        }

        try {
            $lines = '';
            foreach ($pending as [$documentId, $hash]) {
                $exists = Database::getInstance()->query('SELECT 1 FROM document_logs WHERE document_id = ? AND hash = ?', [$documentId, $hash])->fetch();
                if ($exists) {
                    $lines .= json_encode(['ts' => date('c'), 'document_id' => $documentId, 'hash' => $hash]) . "\n";
                }
            }
            if ($lines === '') {
                return;
            }
            if (!is_dir(dirname(self::path()))) {
                @mkdir(dirname(self::path()), 0770, true);
            }
            self::append($lines);
        } catch (\Throwable $e) {
            self::$pending = [...$pending, ...self::$pending];
            error_log('Chain-head journal: ' . $e->getMessage());
        }
    }

    /**
     * Append whole lines, all or nothing; a line cut off earlier gets its line break first, so it cannot swallow a new one.
     */
    private static function append(string $lines): void
    {
        $handle = @fopen(self::path(), 'c+');
        if ($handle === false) {
            throw new \RuntimeException('cannot open ' . self::path());
        }
        flock($handle, LOCK_EX);
        try {
            $size = fstat($handle)['size'];
            if ($size > 0) {
                fseek($handle, -1, SEEK_END);
                $lines = (fread($handle, 1) === "\n" ? '' : "\n") . $lines;
            }
            fseek($handle, 0, SEEK_END);
            if (@fwrite($handle, $lines) !== strlen($lines) || !fflush($handle)) {
                ftruncate($handle, $size);
                throw new \RuntimeException('cannot write ' . self::path());
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The journal's entries and the number of bytes they take up in the file.
     *
     * @return array{entries: array<int, array{ts: string, document_id: int, hash: string}>, bytes: int}
     */
    public static function read(): array
    {
        $handle = is_file(self::path()) ? @fopen(self::path(), 'r') : false;
        if ($handle === false) {
            return ['entries' => [], 'bytes' => 0];
        }
        flock($handle, LOCK_SH);
        $contents = (string) stream_get_contents($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        // A line cut off by a full disk does not decode and is skipped
        $entries = array_filter(array_map(fn ($line) => json_decode($line, true), explode("\n", $contents)), fn ($entry) => isset($entry['ts'], $entry['document_id'], $entry['hash']));

        return ['entries' => array_values($entries), 'bytes' => strlen($contents)];
    }

    /**
     * Remove the first bytes of the file (what read() returned), keeping lines appended since.
     *
     * @param array $keep entries of the removed part that must stay: the ones still missing from the database
     */
    public static function trim(int $bytes, array $keep = []): void
    {
        $handle = $bytes > 0 ? @fopen(self::path(), 'r+') : false;
        if ($handle === false) {
            return;
        }
        flock($handle, LOCK_EX);
        $kept = implode('', array_map(fn ($entry) => json_encode($entry) . "\n", $keep)) . stream_get_contents($handle, null, $bytes);
        // Never longer than the file was, so this needs no disk space
        rewind($handle);
        fwrite($handle, $kept);
        ftruncate($handle, strlen($kept));
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
