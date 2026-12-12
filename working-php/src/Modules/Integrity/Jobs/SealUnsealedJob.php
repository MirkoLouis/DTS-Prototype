<?php

namespace App\Modules\Integrity\Jobs;

use App\Common\Config\Config;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\ChainVerificationService;
use App\Modules\Integrity\UnsealedDocumentClassifier;
use App\Modules\Notifications\NotificationService;
use App\Modules\System\SystemAuditService;

/**
 * Seals the documents the newest Integrity Check sorted as sealable, after sorting each one again now.
 *
 * The check's list is only a starting point: a document that changed since the check (edited row, new entry, a seal
 * that appeared or disappeared) is sorted again, on rows locked until it is sealed, and skipped unless it is still in a
 * sealable group.
 */
class SealUnsealedJob
{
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

        try {
            $context = UnsealedDocumentClassifier::context();
            // Sorted again on the rows sealIf locks, so what is judged sealable is exactly what gets sealed
            $stats = ChainSealService::sealIf($documentIds, fn (array $document, array $logs): bool => self::stillSealable($document, $logs, $context));
        } catch (\Throwable $e) {
            // Batches already committed stay sealed; the queue lists the job under Failed Jobs, the requester hears it here
            $this->notify('Sealing failed', 'Sealing stopped with an error: ' . $e->getMessage() . '. Nothing after the failed batch was sealed. Run the Integrity Check again to see what is left.', 'error');
            throw $e;
        }
        $refusedCodes = array_column($stats['refused'], 0);

        SystemAuditService::record('chain_seals_written', [
            'database' => (string) Config::get('database', 'dbname', ''),
            'source' => 'system_overview',
            'check_id' => $this->checkId,
            'user_id' => $this->userId,
            'documents_sealed' => $stats['documents_sealed'],
            'entries_sealed' => $stats['entries_sealed'],
            'skipped' => $stats['skipped'],
            'refused_documents' => $refusedCodes,
        ]);

        $refused = $refusedCodes === [] ? '' : ' Refused while sealing: ' . implode(', ', $refusedCodes) . '.';
        $this->notify(
            'Sealing finished',
            "{$stats['documents_sealed']} document(s) sealed, {$stats['skipped']} skipped (changed since the check).{$refused} Run the Integrity Check again to confirm.",
            $stats['skipped'] > 0 || $refusedCodes !== [] ? 'warning' : 'success'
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
     * Whether a document verifies and still sorts into a sealable group.
     */
    private static function stillSealable(array $document, array $logs, array $context): bool
    {
        if (!UnsealedDocumentClassifier::needsClassification($document, $logs)) {
            return false;
        }
        $problem = ChainVerificationService::verifyChain($document, $logs, true);

        return in_array(UnsealedDocumentClassifier::classify($document, $logs, $problem, $context)['group'], UnsealedDocumentClassifier::SEALABLE, true);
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
