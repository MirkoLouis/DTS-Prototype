<?php

namespace App\Modules\System;

use App\Common\Config\Config;
use App\Common\Security\IntegrityKey;

/**
 * Append-only audit log for system-level events the database cannot record about itself, such as a
 * backup restore (which replaces the very tables a log row would live in).
 *
 * The log is a file outside the database and outside backups. Each line is JSON:
 * {ts, event, data, prev, mac}. `mac` is an HMAC-SHA256 under APP_INTEGRITY_KEY over the entry,
 * and `prev` is the previous line's mac, so an edited line, a line removed from the middle and
 * reordered lines are all detected by verify(). Lines cut off the end are not: nothing after them
 * records that they existed.
 */
class SystemAuditService
{
    // The same encoding is used to write a line and to compute its mac
    // Invalid UTF-8 (a file name, a tool's error text) is replaced, not rejected, so an entry is never dropped
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    // The last verify() result as [cache key, result]; one full read of the log per process while the file does not change
    private static ?array $verifyCache = null;

    /**
     * Path of the audit log. The test suite keeps its own file in the .test folder.
     */
    public static function path(): string
    {
        return Config::isTesting() ? Config::testPath('logs/system-audit.log') : BASE_PATH . '/storage/logs/system-audit.log';
    }

    /**
     * Append one event.
     *
     * Never throws: the action being recorded has already happened or is about to, so a failed
     * audit write is reported in the PHP error log instead of failing the caller.
     */
    public static function record(string $event, array $data = []): void
    {
        try {
            self::recordOrFail($event, $data);
        } catch (\Throwable $e) {
            error_log("System audit log: could not record {$event}: " . $e->getMessage());
        }
    }

    /**
     * Append one event, or throw when it cannot be written: for changes that must not happen without a record.
     *
     * Call it inside the transaction of the change, so the exception undoes the change.
     *
     * @throws \RuntimeException
     */
    public static function recordOrFail(string $event, array $data = []): void
    {
        // The file is about to change
        self::$verifyCache = null;

        $directory = dirname(self::path());
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }

        // Open for reading and appending without truncating
        $handle = @fopen(self::path(), 'c+');
        if ($handle === false) {
            throw new \RuntimeException('cannot open ' . self::path());
        }

        // One writer at a time, so the web server and the worker chain their entries correctly
        flock($handle, LOCK_EX);
        try {
            $entry = [
                'ts' => date('c'),
                'event' => $event,
                'data' => $data,
                'prev' => self::lastMac($handle),
            ];
            $entry['mac'] = self::macFor($entry);
            $line = json_encode($entry, self::JSON_FLAGS);
            if ($line === false) {
                throw new \RuntimeException('entry could not be encoded: ' . json_last_error_msg());
            }

            // A previous write that was cut off mid-line must not swallow this entry
            $prefix = self::endsWithNewline($handle) ? '' : "\n";

            // A full disk can store only part of the line: take that part back, so no half entry stays behind
            $size = fstat($handle)['size'];
            $bytes = $prefix . $line . "\n";
            fseek($handle, 0, SEEK_END);
            if (@fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle)) {
                ftruncate($handle, $size);
                throw new \RuntimeException('entry could not be written (is the disk full?)');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Check every line of the log.
     *
     * @return array{keyed: bool, entries: int, bad_lines: int[]} `keyed` is false when APP_INTEGRITY_KEY is not
     *         set (the log then only detects accidental damage); `bad_lines` holds 1-based line numbers
     */
    public static function verify(): array
    {
        // The result is cached for this process, keyed by the file's path, size and modification time and by the key, and dropped by record()
        clearstatcache(true, self::path());
        $stat = @stat(self::path());
        $cacheKey = implode('|', [self::path(), $stat ? $stat['size'] : 'none', $stat ? $stat['mtime'] : 'none', hash('sha256', self::key())]);
        if (self::$verifyCache !== null && self::$verifyCache[0] === $cacheKey) {
            return self::$verifyCache[1];
        }

        $result = self::verifyFile();
        self::$verifyCache = [$cacheKey, $result];

        return $result;
    }

    /**
     * Read and check every line of the file (verify() without the cache).
     */
    private static function verifyFile(): array
    {
        $result = ['keyed' => self::key() !== '', 'entries' => 0, 'bad_lines' => []];
        if (!is_file(self::path())) {
            return $result;
        }

        // Read under a shared lock, so a line that is being written right now is not reported as altered
        $handle = fopen(self::path(), 'r');
        flock($handle, LOCK_SH);
        $contents = (string) stream_get_contents($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        $previousMac = '';
        $lines = array_values(array_filter(explode("\n", $contents), 'strlen'));
        foreach ($lines as $index => $line) {
            // A line is good when it is an entry, links to the line before it, and its mac matches its contents
            $entry = json_decode($line, true);
            $intact = is_array($entry)
                && isset($entry['mac'])
                && ($entry['prev'] ?? null) === $previousMac
                && hash_equals(self::macFor($entry), (string) $entry['mac']);
            if (!$intact) {
                $result['bad_lines'][] = $index + 1;
            }
            $previousMac = is_array($entry) ? (string) ($entry['mac'] ?? '') : '';
        }
        $result['entries'] = count($lines);

        return $result;
    }

    /**
     * Look for an event whose data contains the given values, after verifying the whole log.
     *
     * @param array $dataMatch key => value pairs that must all appear in the event's data
     * @return array{verified: bool, found: bool, ts: ?string} `verified` is false when any line fails verification; callers
     *         that use the answer as a safety anchor must then fail closed (the answer cannot be trusted). `ts` is the
     *         time of the earliest matching event, or null.
     */
    public static function lookup(string $event, array $dataMatch): array
    {
        $verified = self::verify()['bad_lines'] === [];
        $matches = self::matchingEntries($event, $dataMatch);

        return ['verified' => $verified, 'found' => $matches !== [], 'ts' => $matches === [] ? null : (string) ($matches[0]['ts'] ?? '')];
    }

    /**
     * The time of the newest event whose data contains the given values, after verifying the whole log.
     *
     * @return array{verified: bool, ts: ?string} see lookup() for `verified`; `ts` is null when nothing matches
     */
    public static function latest(string $event, array $dataMatch): array
    {
        $verified = self::verify()['bad_lines'] === [];
        $matches = self::matchingEntries($event, $dataMatch);

        return ['verified' => $verified, 'ts' => $matches === [] ? null : (string) (end($matches)['ts'] ?? '')];
    }

    /**
     * Every entry of the given event whose data contains all the given values, oldest first.
     */
    private static function matchingEntries(string $event, array $dataMatch): array
    {
        if (!is_file(self::path())) {
            return [];
        }

        // Read under a shared lock, then look at each line
        $handle = fopen(self::path(), 'r');
        flock($handle, LOCK_SH);
        $contents = (string) stream_get_contents($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        $matches = [];
        foreach (array_filter(explode("\n", $contents), 'strlen') as $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry) || ($entry['event'] ?? null) !== $event) {
                continue;
            }
            // Every requested value must match
            if (array_diff_assoc($dataMatch, (array) ($entry['data'] ?? [])) === []) {
                $matches[] = $entry;
            }
        }

        return $matches;
    }

    /**
     * The mac of an entry: keyed with APP_INTEGRITY_KEY, or a plain SHA-256 when no key is set.
     */
    private static function macFor(array $entry): string
    {
        unset($entry['mac']);
        $payload = json_encode($entry, self::JSON_FLAGS);
        $key = self::key();

        return $key !== '' ? hash_hmac('sha256', $payload, $key) : hash('sha256', $payload);
    }

    /**
     * The raw integrity key, or an empty string when none (or an invalid one) is configured.
     */
    private static function key(): string
    {
        return IntegrityKey::raw() ?? '';
    }

    /**
     * Whether the locked file is empty or ends with a line break.
     *
     * @param resource $handle
     */
    private static function endsWithNewline($handle): bool
    {
        $size = fstat($handle)['size'] ?? 0;
        if ($size === 0) {
            return true;
        }
        fseek($handle, -1, SEEK_END);

        return fread($handle, 1) === "\n";
    }

    /**
     * Mac of the last line in the locked file, or an empty string for an empty file.
     *
     * @param resource $handle
     */
    private static function lastMac($handle): string
    {
        $size = fstat($handle)['size'] ?? 0;
        if ($size === 0) {
            return '';
        }

        // Entries are short, so the last complete line is within the final 64 KB
        $chunk = min($size, 65536);
        fseek($handle, -$chunk, SEEK_END);
        $lines = array_values(array_filter(explode("\n", (string) fread($handle, $chunk)), 'strlen'));
        $last = json_decode((string) end($lines), true);

        return is_array($last) ? (string) ($last['mac'] ?? '') : '';
    }
}
