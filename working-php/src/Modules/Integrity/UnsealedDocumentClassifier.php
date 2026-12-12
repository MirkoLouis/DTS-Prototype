<?php

namespace App\Modules\Integrity;

use App\Common\Config\Config;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\System\SystemAuditService;

/**
 * Sorts a document with missing seals by its evidence, so only data that is safe to trust can be sealed in bulk.
 *
 * The legitimate sources of unsealed data (a backup or import from before the seals) carry no seals at all and were
 * written before the database was sealed. A partly sealed chain, an entry written after sealing (the app seals every
 * entry it writes), or a chain rolled back behind the newest checkpoint without a restore looks like removed seals and
 * goes to review. Entry times are trustworthy here because they are inside the signed block hash.
 */
class UnsealedDocumentClassifier
{
    public const EXPECTED = 'expected';
    public const EXPECTED_CHECKPOINT = 'expected_checkpoint';
    public const REVIEW = 'review';
    public const REFUSED = 'refused';

    // Groups the bulk action may seal
    public const SEALABLE = [self::EXPECTED, self::EXPECTED_CHECKPOINT];

    /**
     * The facts every classification of one run shares: audit log state, sealing cutoff, checkpoint, restore since it.
     *
     * @return array{audit_verified: bool, cutoff: ?string, checkpoint: ?array, restored_after_checkpoint: bool}
     */
    public static function context(): array
    {
        return self::contextFrom(
            SystemAuditService::lookup(ChainSealService::SEALED_EVENT, ['database' => (string) Config::get('database', 'dbname', '')]),
            SystemAuditService::latest('backup_restored', []),
            (new ChainCheckpointJob())->latestIntactHeads()
        );
    }

    /**
     * The context from the audit-log answers and the checkpoint; a record whose time cannot be read fails closed.
     *
     * @param array{verified: bool, found: bool, ts: ?string} $sealed SystemAuditService::lookup() of the sealing event
     * @param array{verified: bool, ts: ?string} $restored SystemAuditService::latest() of the restore event
     */
    public static function contextFrom(array $sealed, array $restored, ?array $checkpoint): array
    {
        // A record that exists without a readable time cannot anchor anything: treat the log as untrusted (everything to review)
        $timesReadable = (!$sealed['found'] || self::readableTime($sealed['ts'])) && ($restored['ts'] === null || self::readableTime($restored['ts']));

        $restoredAfterCheckpoint = $timesReadable && $checkpoint !== null && $restored['ts'] !== null
            && self::time($restored['ts']) > self::time($checkpoint['created_at']);

        return [
            'audit_verified' => $sealed['verified'] && $restored['verified'] && $timesReadable,
            'cutoff' => $sealed['found'] && $timesReadable ? $sealed['ts'] : null,
            'checkpoint' => $checkpoint,
            'restored_after_checkpoint' => $restoredAfterCheckpoint,
        ];
    }

    /**
     * Whether a value is a non-empty date and time PHP can read.
     */
    private static function readableTime(?string $value): bool
    {
        if ($value === null || trim($value) === '') {
            return false;
        }
        try {
            self::time($value);
            return true;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Whether a document has entries and is missing any entry seal or its chain seal.
     */
    public static function needsClassification(array $document, array $logs): bool
    {
        if ($logs === []) {
            return false;
        }
        if (((string) ($document['chain_seal'] ?? '')) === '') {
            return true;
        }
        foreach ($logs as $log) {
            if (((string) ($log['seal'] ?? '')) === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The group of one document and the reason, checked in a fixed order (the first rule that applies decides).
     *
     * @param ?string $chainProblem the result of ChainVerificationService::verifyChain() (null when the chain verifies)
     * @return array{group: string, reason: string}
     */
    public static function classify(array $document, array $logs, ?string $chainProblem, array $context): array
    {
        if ($chainProblem !== null) {
            return ['group' => self::REFUSED, 'reason' => $chainProblem];
        }
        // Without a trustworthy audit log neither the cutoff nor the restore record can be relied on
        if (!$context['audit_verified']) {
            return ['group' => self::REVIEW, 'reason' => 'the system audit log does not verify'];
        }
        if (!self::whollyUnsealed($document, $logs)) {
            return ['group' => self::REVIEW, 'reason' => 'partly sealed: a seal may have been removed'];
        }
        if ($context['cutoff'] !== null && self::anyEntryAtOrAfter($logs, $context['cutoff'])) {
            return ['group' => self::REVIEW, 'reason' => 'an unsealed entry is dated after the database was sealed'];
        }

        $checkpointHead = $context['checkpoint']['heads'][(string) $document['id']] ?? null;
        $hashes = array_column($logs, 'hash');
        // The checkpoint's head is no longer in the chain: entries were deleted or a backup was restored
        if ($checkpointHead !== null && !in_array($checkpointHead, $hashes, true) && !$context['restored_after_checkpoint']) {
            return ['group' => self::REVIEW, 'reason' => 'its chain is behind the newest checkpoint with no restore since'];
        }
        if ($checkpointHead !== null && $checkpointHead === end($hashes)) {
            return ['group' => self::EXPECTED_CHECKPOINT, 'reason' => 'matches the newest checkpoint'];
        }

        return ['group' => self::EXPECTED, 'reason' => 'unsealed data from before sealing'];
    }

    /**
     * Whether neither the document nor any of its entries carries a seal.
     */
    private static function whollyUnsealed(array $document, array $logs): bool
    {
        if (((string) ($document['chain_seal'] ?? '')) !== '') {
            return false;
        }
        foreach ($logs as $log) {
            if (((string) ($log['seal'] ?? '')) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether any entry's time is at or after the given audit-log time.
     */
    private static function anyEntryAtOrAfter(array $logs, string $cutoff): bool
    {
        $cutoffTime = self::time($cutoff);
        foreach ($logs as $log) {
            if (self::time((string) $log['created_at']) >= $cutoffTime) {
                return true;
            }
        }

        return false;
    }

    /**
     * Unix time of a log time (Asia/Manila, no offset) or an ISO-8601 audit time (with offset).
     */
    private static function time(string $value): int
    {
        return (new \DateTimeImmutable($value, new \DateTimeZone(HashChainService::APP_TIMEZONE)))->getTimestamp();
    }
}
