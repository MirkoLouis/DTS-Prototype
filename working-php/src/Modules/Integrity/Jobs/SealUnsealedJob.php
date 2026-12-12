<?php

namespace App\Modules\Integrity\Jobs;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\ChainVerificationService;
use App\Modules\Integrity\UnsealedDocumentClassifier;
use App\Modules\Notifications\NotificationService;
use App\Modules\System\SystemAuditService;

/**
 * Seals the documents the newest Integrity Check sorted as sealable, after sorting each one again now.
 *
 * The check's list is only a starting point: a document that changed since the check (edited row, new entry, a seal
 * that appeared or disappeared) is sorted again and skipped unless it is still in a sealable group.
 */
class SealUnsealedJob
{
    // Documents sorted and sealed per round, so one transaction and one query stay small
    private const BATCH_SIZE = 500;

    /**
     * Remember which check's list to seal and who asked (to notify them); the PIN was checked in the request.
     */
    public function __construct(private string $checkId, private int $userId)
    {
    }

    /**
     * Sort the listed documents again and seal those still sealable; record the run and notify the requester.
     */
    public function handle(): void
    {
        $documentIds = $this->listedDocumentIds();
        if ($documentIds === null) {
            $this->notify('Sealing not started', 'The integrity check result is out of date. Run the Integrity Check again, then seal from its results.', 'warning');
            return;
        }

        $context = UnsealedDocumentClassifier::context();
        $totals = ['documents_sealed' => 0, 'entries_sealed' => 0, 'refused' => [], 'skipped' => 0];
        foreach (array_chunk($documentIds, self::BATCH_SIZE) as $batch) {
            $stillSealable = $this->stillSealable($batch, $context);
            $totals['skipped'] += count($batch) - count($stillSealable);
            if ($stillSealable === []) {
                continue;
            }
            // Missing seals are allowed only for the documents just sorted as sealable; each chain is verified again while sealing
            $stats = ChainSealService::sealExisting(false, $stillSealable, true, true);
            $totals['documents_sealed'] += $stats['documents_sealed'];
            $totals['entries_sealed'] += $stats['entries_sealed'];
            $totals['refused'] = array_merge($totals['refused'], array_column($stats['refused'], 0));
        }

        SystemAuditService::record('chain_seals_written', [
            'database' => (string) Config::get('database', 'dbname', ''),
            'source' => 'system_overview',
            'check_id' => $this->checkId,
            'user_id' => $this->userId,
            'documents_sealed' => $totals['documents_sealed'],
            'entries_sealed' => $totals['entries_sealed'],
            'skipped' => $totals['skipped'],
            'refused_documents' => $totals['refused'],
        ]);

        $refused = $totals['refused'] === [] ? '' : ' Refused while sealing: ' . implode(', ', $totals['refused']) . '.';
        $this->notify(
            'Sealing finished',
            "{$totals['documents_sealed']} document(s) sealed, {$totals['skipped']} skipped (changed since the check).{$refused} Run the Integrity Check again to confirm.",
            $totals['skipped'] > 0 || $totals['refused'] !== [] ? 'warning' : 'success'
        );
    }

    /**
     * The newest check's sealable document ids, or null when the list is missing or belongs to another check.
     */
    private function listedDocumentIds(): ?array
    {
        $path = IntegrityCheckJob::sealablePath();
        $list = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($list) || ($list['check_id'] ?? null) !== $this->checkId) {
            return null;
        }

        return array_map('intval', (array) ($list['document_ids'] ?? []));
    }

    /**
     * The ids of the given documents that verify and still sort into a sealable group.
     */
    private function stillSealable(array $documentIds, array $context): array
    {
        $db = Database::getInstance();
        $placeholders = implode(',', array_fill(0, count($documentIds), '?'));
        $documents = $db->query("SELECT * FROM documents WHERE id IN ($placeholders) ORDER BY id", $documentIds)->fetchAll();
        $logsByDocument = [];
        foreach ($db->query("SELECT * FROM document_logs WHERE document_id IN ($placeholders) ORDER BY document_id, id", $documentIds)->fetchAll() as $log) {
            $logsByDocument[$log['document_id']][] = $log;
        }

        $sealable = [];
        foreach ($documents as $document) {
            $logs = $logsByDocument[$document['id']] ?? [];
            if (!UnsealedDocumentClassifier::needsClassification($document, $logs)) {
                continue;
            }
            $problem = ChainVerificationService::verifyChain($document, $logs, true);
            $group = UnsealedDocumentClassifier::classify($document, $logs, $problem, $context)['group'];
            if (in_array($group, UnsealedDocumentClassifier::SEALABLE, true)) {
                $sealable[] = (int) $document['id'];
            }
        }

        return $sealable;
    }

    /**
     * Notify the requester; a failed notification is logged, never thrown (the sealing has already happened).
     */
    private function notify(string $title, string $message, string $type): void
    {
        try {
            (new NotificationService())->notifyUser($this->userId, $title, $message, $type);
        } catch (\Throwable $e) {
            error_log("Sealing for check {$this->checkId}: could not notify user {$this->userId}: " . $e->getMessage());
        }
    }
}
