<?php

namespace Tests\Support;

use App\Common\Database\Database;
use App\Modules\Documents\DocumentPolicy;
use App\Modules\Integrity\ChainVerificationService;
use App\Modules\Integrity\DigitalSignatureService;
use App\Modules\Integrity\HashChainService;
use App\Modules\Users\UserModel;
use RuntimeException;

/**
 * What the pre-action check and an integrity audit flag after a tamper tactic, and which documents an audit may flag.
 */
final class TamperDetection
{
    // Documents read per query; the stored lists of the audit hold at most 1,000 items
    private const DOCUMENT_CHUNK = 500;
    private const LIST_CHUNK = 1000;

    /**
     * Whether the pre-action integrity check refuses the admin and the document is now frozen.
     */
    public static function preAction(int $documentId, int $adminId): bool
    {
        $connection = Database::getInstance()->getConnection();
        $row = self::documentRow($documentId);

        // The policy writes its freeze entry inside a transaction, as the workflow service runs it
        $connection->beginTransaction();
        $allowed = (new DocumentPolicy())->process(UserModel::findById($adminId), $row);
        $connection->commit();

        return !$allowed && self::documentRow($documentId)['status'] === 'frozen';
    }

    /**
     * Whether the newest entry of the document is a System Auto-Freeze: no user, and a signature that verifies with the
     * system key over the message built from the stored hash of the entry before it.
     */
    public static function newestEntryIsSystemFreeze(int $documentId): bool
    {
        $newest = Database::getInstance()->query('SELECT * FROM document_logs WHERE document_id = :id ORDER BY id DESC LIMIT 1', [':id' => $documentId])->fetch();
        if (!$newest || $newest['action'] !== 'System Auto-Freeze' || $newest['user_id'] !== null) {
            return false;
        }

        // The real previous hash is the stored hash of the entry before, never the newest entry's own previous_hash column
        $previous = Database::getInstance()->query(
            'SELECT hash FROM document_logs WHERE document_id = :id AND id < :newest ORDER BY id DESC LIMIT 1',
            [':id' => $documentId, ':newest' => $newest['id']]
        )->fetchColumn();
        $message = HashChainService::signedMessage(
            $documentId,
            $newest['action'],
            HashChainService::logTimestamp($newest['created_at']),
            $previous === false ? HashChainService::GENESIS_HASH : $previous,
            (string) $newest['document_state_hash'],
            (string) ($newest['remarks'] ?? '')
        );

        return DigitalSignatureService::verifySignature(null, $newest['created_at'], $message, $newest['signature'])['valid'];
    }

    /**
     * The audit channels that flag one document: live state, log entry, chain seal, entry seal, checkpoint file or head.
     *
     * @return list<string>
     */
    public static function channels(array $results, int $documentId, string $trackingCode): array
    {
        $channels = [];

        // Live state differs from the newest sealed state
        if (in_array($trackingCode, $results['mismatched_document_tracking_codes'], true)) {
            $channels[] = 'live_state';
        }

        // A surviving log entry of this document fails its chain hash or signature
        $logIds = array_map('intval', Database::getInstance()->query('SELECT id FROM document_logs WHERE document_id = :id', [':id' => $documentId])->fetchAll(\PDO::FETCH_COLUMN));
        if (array_intersect($logIds, array_map('intval', $results['mismatched_ids']))) {
            $channels[] = 'log_entry';
        }

        // The document's chain seal fails (status, step, holder, decline reason or chain head changed)
        if (in_array($trackingCode, $results['invalid_chain_seal_tracking_codes'], true)) {
            $channels[] = 'chain_seal';
        }

        // A surviving entry of this document has an invalid entry seal
        if (array_intersect($logIds, array_map('intval', $results['invalid_entry_seal_ids']))) {
            $channels[] = 'entry_seal';
        }

        // The checkpoint file is altered or a recorded chain head of this document is gone
        $checkpoint = $results['checkpoint'];
        if ($checkpoint !== null && !$checkpoint['file_intact']) {
            $channels[] = 'checkpoint_file';
        }
        if ($checkpoint !== null && in_array($documentId, $checkpoint['missing_document_ids'], true)) {
            $channels[] = 'checkpoint_head';
        }

        return $channels;
    }

    /**
     * Ids of every document any audit channel flags, sorted.
     *
     * A cut list of failing entries is recomputed from the chains. Any other cut list, and a checkpoint file that is not
     * intact (it belongs to no single document), throw, because a partial or unattributable result must not pass as a check.
     *
     * @return list<int>
     */
    public static function flaggedDocuments(array $results): array
    {
        $checkpoint = $results['checkpoint'];
        if ($checkpoint !== null && !$checkpoint['file_intact']) {
            throw new RuntimeException('The checkpoint file is not intact: it belongs to no single document, so the flagged documents cannot be named.');
        }
        self::assertComplete('mismatched_document_tracking_codes', $results['mismatched_document_tracking_codes'], (int) $results['live_state_errors_count']);
        self::assertComplete('invalid_entry_seal_ids', $results['invalid_entry_seal_ids'], (int) $results['invalid_entry_seals']);
        self::assertComplete('invalid_chain_seal_tracking_codes', $results['invalid_chain_seal_tracking_codes'], (int) $results['invalid_chain_seals']);
        if ($checkpoint !== null) {
            self::assertComplete('missing_document_ids', $checkpoint['missing_document_ids'], (int) $checkpoint['missing_heads']);
        }

        $flagged = self::documentsOfEntries(self::failingEntryIds($results));
        $flagged = array_merge(
            $flagged,
            self::documentsOfEntries(array_map('intval', $results['invalid_entry_seal_ids'])),
            self::documentIdsByTrackingCode($results['mismatched_document_tracking_codes']),
            self::documentIdsByTrackingCode($results['invalid_chain_seal_tracking_codes']),
            array_map('intval', $checkpoint['missing_document_ids'] ?? [])
        );

        return self::sortedUnique($flagged);
    }

    /**
     * The documents an audit may flag after a tactic: the tampered one, plus every document with an entry signed by an
     * account whose key was planted, dated in the period the planted key is the valid one.
     *
     * Computed from the database alone. A planted key is a history row with an id above $lastKeyHistoryId.
     *
     * @return list<int>
     */
    public static function expectedFlagged(int $tamperedId, int $lastKeyHistoryId): array
    {
        $db = Database::getInstance();
        $planted = $db->query('SELECT DISTINCT user_id FROM user_public_key_histories WHERE id > :last', [':last' => $lastKeyHistoryId])->fetchAll(\PDO::FETCH_COLUMN);

        $flagged = [$tamperedId];
        foreach ($planted as $userId) {
            $histories = $db->query(
                'SELECT id, activated_at, deactivated_at FROM user_public_key_histories WHERE user_id = :uid ORDER BY activated_at DESC, id DESC',
                [':uid' => $userId]
            )->fetchAll();
            $entries = $db->query('SELECT document_id, created_at FROM document_logs WHERE user_id = :uid', [':uid' => $userId]);
            foreach ($entries as $entry) {
                if (self::validKeyHistoryId($histories, $entry['created_at']) > $lastKeyHistoryId) {
                    $flagged[] = (int) $entry['document_id'];
                }
            }
        }

        return self::sortedUnique($flagged);
    }

    // Id of the history row that is the user's valid key at a time, by the rule of DigitalSignatureService::publicKeyAt(): newest activation first, then newest id
    private static function validKeyHistoryId(array $histories, string $createdAt): ?int
    {
        $time = strtotime($createdAt);
        foreach ($histories as $history) {
            $activatedAt = strtotime($history['activated_at']);
            $deactivatedAt = $history['deactivated_at'] ? strtotime($history['deactivated_at']) : null;
            if ($activatedAt <= $time && ($deactivatedAt === null || $deactivatedAt >= $time)) {
                return (int) $history['id'];
            }
        }

        return null;
    }

    // Ids of the failing log entries: the stored list when it is whole, otherwise the recomputed one
    private static function failingEntryIds(array $results): array
    {
        $stored = array_map('intval', $results['mismatched_ids']);
        $total = (int) $results['total_mismatched_ids'];
        if (count($stored) === $total) {
            return $stored;
        }
        if (count($stored) > $total) {
            throw new RuntimeException(sprintf('mismatched_ids holds %d ids but total_mismatched_ids is %d.', count($stored), $total));
        }

        $recomputed = self::recomputeFailingEntries();
        if (count($recomputed) !== $total) {
            throw new RuntimeException(sprintf('Recomputing the chains found %d failing entries, but total_mismatched_ids is %d.', count($recomputed), $total));
        }

        return $recomputed;
    }

    // Walk every chain as the integrity check does and return the ids of the entries failing hash, link or signature
    private static function recomputeFailingEntries(): array
    {
        // Keys planted since the last read must be seen
        DigitalSignatureService::clearKeyCache();
        $db = Database::getInstance();
        $failing = [];
        $lastDocumentId = 0;

        while (true) {
            $documentIds = $db->query('SELECT id FROM documents WHERE id > :last ORDER BY id ASC LIMIT ' . self::DOCUMENT_CHUNK, [':last' => $lastDocumentId])->fetchAll(\PDO::FETCH_COLUMN);
            if ($documentIds === []) {
                return $failing;
            }
            $lastDocumentId = (int) end($documentIds);

            $placeholders = implode(',', array_fill(0, count($documentIds), '?'));
            $expectedPreviousHash = HashChainService::GENESIS_HASH;
            $currentDocumentId = null;
            $logs = $db->query("SELECT * FROM document_logs WHERE document_id IN ({$placeholders}) ORDER BY document_id ASC, id ASC", $documentIds);
            foreach ($logs as $log) {
                // Every chain starts from the genesis hash
                if ($log['document_id'] !== $currentDocumentId) {
                    $currentDocumentId = $log['document_id'];
                    $expectedPreviousHash = HashChainService::GENESIS_HASH;
                }
                $checks = ChainVerificationService::checkEntry($log, $expectedPreviousHash);
                if (!$checks['hash'] || !$checks['link'] || !$checks['signature']) {
                    $failing[] = (int) $log['id'];
                }
                $expectedPreviousHash = $log['hash'];
            }
        }
    }

    // A stored list shorter than its true count could hide flagged documents
    private static function assertComplete(string $list, array $items, int $total): void
    {
        if (count($items) < $total) {
            throw new RuntimeException(sprintf('%s holds %d items but its true count is %d: the list is cut.', $list, count($items), $total));
        }
    }

    // Documents the given log entries belong to
    private static function documentsOfEntries(array $entryIds): array
    {
        return self::distinctDocuments('SELECT DISTINCT document_id FROM document_logs WHERE id IN (%s)', $entryIds);
    }

    // Ids of the documents with the given tracking codes
    private static function documentIdsByTrackingCode(array $trackingCodes): array
    {
        return self::distinctDocuments('SELECT id FROM documents WHERE tracking_code IN (%s)', $trackingCodes);
    }

    // Run a query with one IN list in chunks and return the integer ids it selects
    private static function distinctDocuments(string $sqlWithPlaceholders, array $values): array
    {
        $ids = [];
        foreach (array_chunk($values, self::LIST_CHUNK) as $chunk) {
            $sql = sprintf($sqlWithPlaceholders, implode(',', array_fill(0, count($chunk), '?')));
            $ids = array_merge($ids, array_map('intval', Database::getInstance()->query($sql, array_values($chunk))->fetchAll(\PDO::FETCH_COLUMN)));
        }

        return $ids;
    }

    // Unique integers in ascending order
    private static function sortedUnique(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    // The live document row
    private static function documentRow(int $documentId): array
    {
        return Database::getInstance()->query('SELECT * FROM documents WHERE id = :id', [':id' => $documentId])->fetch();
    }
}
