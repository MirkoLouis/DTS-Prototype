<?php

namespace App\Modules\Integrity;

use App\Common\Utils\LockedJsonFile;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;

/**
 * The newest Integrity Check's bulk-sealable documents and whether a seal job is working on them.
 *
 * While queued, the "Seal N documents" button is replaced by a running notice and a second request is refused.
 * When the job ends, the documents it sealed (or found sealed) leave the list and the rest stay; a failed job leaves
 * the list as it was. Either way the list is released, so it can be sealed again.
 *
 * File: {"check_id": string, "document_ids": [id, ...], "checkpoint_ids": [id, ...], "queued": bool}
 * (checkpoint_ids is the part of document_ids whose newest head matches the checkpoint)
 */
class SealableList
{
    /** queue() outcomes */
    public const QUEUED = 'queued';
    public const ALREADY_QUEUED = 'already_queued';
    public const EMPTY = 'empty';
    public const STALE = 'stale';

    /**
     * Replace the list with a new check's sealable documents (not queued).
     */
    public static function write(string $checkId, array $documentIds, array $checkpointIds): void
    {
        LockedJsonFile::write(IntegrityCheckJob::sealablePath(), [
            'check_id' => $checkId,
            'document_ids' => array_values(array_map('intval', $documentIds)),
            'checkpoint_ids' => array_values(array_map('intval', $checkpointIds)),
            'queued' => false,
        ]);
    }

    /**
     * The list of the given check, or null when it is not the newest check.
     *
     * @return array{document_ids: int[], checkpoint_ids: int[], queued: bool}|null
     */
    public static function current(string $checkId): ?array
    {
        return self::ofCheck(LockedJsonFile::read(IntegrityCheckJob::sealablePath()), $checkId);
    }

    /**
     * Mark the list queued in one locked step, so two requests cannot both queue it; returns one of the outcome constants.
     */
    public static function queue(string $checkId): string
    {
        $outcome = self::STALE;
        LockedJsonFile::change(IntegrityCheckJob::sealablePath(), function (?array $data) use ($checkId, &$outcome) {
            $list = self::ofCheck($data, $checkId);
            if ($list === null) {
                return null;
            }
            if ($list['document_ids'] === []) {
                $outcome = self::EMPTY;
                return null;
            }
            if ($list['queued']) {
                $outcome = self::ALREADY_QUEUED;
                return null;
            }
            $outcome = self::QUEUED;

            return ['check_id' => $checkId, 'queued' => true] + $list;
        });

        return $outcome;
    }

    /**
     * A seal job ended: release the list and drop the documents that are now sealed.
     */
    public static function settle(string $checkId, array $sealedIds): void
    {
        LockedJsonFile::change(IntegrityCheckJob::sealablePath(), function (?array $data) use ($checkId, $sealedIds) {
            $list = self::ofCheck($data, $checkId);
            // A newer check replaced the list: nothing of this job is in it
            if ($list === null) {
                return null;
            }
            $sealed = array_flip(array_map('intval', $sealedIds));
            $keep = fn (array $ids) => array_values(array_filter($ids, fn (int $id) => !isset($sealed[$id])));

            return [
                'check_id' => $checkId,
                'document_ids' => $keep($list['document_ids']),
                'checkpoint_ids' => $keep($list['checkpoint_ids']),
                'queued' => false,
            ];
        });
    }

    /**
     * The file's data as a list with every part present, or null when it is missing or belongs to another check.
     */
    private static function ofCheck(?array $data, string $checkId): ?array
    {
        if ($data === null || ($data['check_id'] ?? null) !== $checkId) {
            return null;
        }

        return [
            'document_ids' => array_map('intval', (array) ($data['document_ids'] ?? [])),
            'checkpoint_ids' => array_map('intval', (array) ($data['checkpoint_ids'] ?? [])),
            'queued' => (bool) ($data['queued'] ?? false),
        ];
    }
}
