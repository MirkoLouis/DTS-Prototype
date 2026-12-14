<?php

namespace App\Modules\Integrity;

use App\Common\Database\Database;
use App\Common\Security\IntegrityKey;

/**
 * Narrows a stored Integrity Check result's seal failures to those that still fail now.
 *
 * Sealing from the check (or by command) fixes seal failures after the check ran; the issues table and Freeze All work
 * from the stored result, so without this they would keep showing, and freezing, documents that are sealed by now.
 * Only seal failures are rechecked: a broken hash link or a changed document is not something sealing can fix.
 */
class SealRecheck
{
    /**
     * The given log entry ids whose entry seal still does not verify (an entry that no longer exists is dropped).
     */
    public static function failingEntrySealIds(array $logIds): array
    {
        $logIds = array_values(array_unique(array_map('intval', $logIds)));
        // Without the key no seal can be checked: the stored result stands
        if ($logIds === [] || !IntegrityKey::isConfigured()) {
            return $logIds;
        }
        $placeholders = implode(',', array_fill(0, count($logIds), '?'));
        $logs = Database::getInstance()->query("SELECT id, hash, document_snapshot, seal FROM document_logs WHERE id IN ($placeholders)", $logIds)->fetchAll();
        $failing = array_map(fn (array $log) => (int) $log['id'], array_filter($logs, fn (array $log) => !ChainSealService::entrySealIsValid($log)));

        // In the order of the stored result
        return array_values(array_intersect($logIds, $failing));
    }

    /**
     * The given tracking codes whose document's chain seal still does not verify (a document that no longer exists is dropped).
     */
    public static function failingChainSealCodes(array $trackingCodes): array
    {
        $trackingCodes = array_values(array_unique(array_map('strval', $trackingCodes)));
        if ($trackingCodes === [] || !IntegrityKey::isConfigured()) {
            return $trackingCodes;
        }
        $placeholders = implode(',', array_fill(0, count($trackingCodes), '?'));
        $documents = Database::getInstance()->query("SELECT * FROM documents WHERE tracking_code IN ($placeholders)", $trackingCodes)->fetchAll();
        $failing = array_map(fn (array $document) => (string) $document['tracking_code'], array_filter($documents, fn (array $document) => !ChainSealService::documentSealIsValid($document)));

        return array_values(array_intersect($trackingCodes, $failing));
    }
}
