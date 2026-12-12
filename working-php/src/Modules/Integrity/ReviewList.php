<?php

namespace App\Modules\Integrity;

use App\Modules\Integrity\Jobs\IntegrityCheckJob;

/**
 * The newest Integrity Check's review documents and which of them a seal job is working on.
 *
 * Documents queued for sealing are "pending": hidden from the review modal and its count, so they cannot be queued twice.
 * When the job ends, the ones it sealed leave the list for good and the rest (skipped, or the job failed) come back.
 * The request and the job both change the file, so every change happens under an exclusive lock.
 *
 * File: {"check_id": string, "documents": [[id, tracking code, reason], ...], "pending": [id, ...]}
 */
class ReviewList
{
    /**
     * Replace the list with a new check's review documents (nothing pending).
     */
    public static function write(string $checkId, array $documents): void
    {
        self::change(fn () => ['check_id' => $checkId, 'documents' => array_values($documents), 'pending' => []]);
    }

    /**
     * The review documents of the given check that are not pending, or null when it is not the newest check.
     *
     * @return array<int, array{0: int, 1: string, 2: string}>|null
     */
    public static function visible(string $checkId): ?array
    {
        $list = self::read();
        if ($list === null || $list['check_id'] !== $checkId) {
            return null;
        }
        $pending = array_flip($list['pending']);

        return array_values(array_filter($list['documents'], fn (array $row) => !isset($pending[(int) $row[0]])));
    }

    /**
     * All review document ids of the given check, pending ones included, or null when it is not the newest check.
     */
    public static function allIds(string $checkId): ?array
    {
        $list = self::read();
        if ($list === null || $list['check_id'] !== $checkId) {
            return null;
        }

        return array_map(fn (array $row) => (int) $row[0], $list['documents']);
    }

    /**
     * Hide the given documents while a seal job works on them; false when the check is no longer the newest.
     */
    public static function markPending(string $checkId, array $ids): bool
    {
        $marked = false;
        self::change(function (?array $list) use ($checkId, $ids, &$marked) {
            if ($list === null || $list['check_id'] !== $checkId) {
                return null;
            }
            $marked = true;
            $list['pending'] = array_values(array_unique(array_merge($list['pending'], array_map('intval', $ids))));

            return $list;
        });

        return $marked;
    }

    /**
     * A seal job ended: its documents stop being pending, and those it sealed leave the list.
     */
    public static function settle(string $checkId, array $ids, array $sealedIds): void
    {
        self::change(function (?array $list) use ($checkId, $ids, $sealedIds) {
            // A newer check replaced the list: nothing of this job is in it
            if ($list === null || $list['check_id'] !== $checkId) {
                return null;
            }
            $ended = array_flip(array_map('intval', $ids));
            $sealed = array_flip(array_map('intval', $sealedIds));
            $list['pending'] = array_values(array_filter($list['pending'], fn (int $id) => !isset($ended[$id])));
            $list['documents'] = array_values(array_filter($list['documents'], fn (array $row) => !isset($sealed[(int) $row[0]])));

            return $list;
        });
    }

    /**
     * The whole list, or null when there is none or it cannot be read.
     */
    private static function read(): ?array
    {
        $path = IntegrityCheckJob::reviewPath();
        if (!is_file($path)) {
            return null;
        }
        $handle = fopen($path, 'r');
        flock($handle, LOCK_SH);
        $contents = (string) stream_get_contents($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        return self::decode($contents);
    }

    /**
     * Read, change and write the list under one exclusive lock; the callback returns the new list, or null to leave it.
     */
    private static function change(callable $update): void
    {
        $path = IntegrityCheckJob::reviewPath();
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $handle = fopen($path, 'c+');
        flock($handle, LOCK_EX);
        try {
            $new = $update(self::decode((string) stream_get_contents($handle)));
            if ($new !== null) {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, json_encode($new));
                fflush($handle);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The list from the file's text with every part present, or null when the text is not a list.
     */
    private static function decode(string $contents): ?array
    {
        $list = json_decode($contents, true);
        if (!is_array($list) || !is_string($list['check_id'] ?? null)) {
            return null;
        }

        return [
            'check_id' => $list['check_id'],
            'documents' => (array) ($list['documents'] ?? []),
            'pending' => array_map('intval', (array) ($list['pending'] ?? [])),
        ];
    }
}
