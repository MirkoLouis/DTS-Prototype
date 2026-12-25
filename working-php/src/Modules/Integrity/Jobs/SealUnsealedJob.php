<?php

namespace App\Modules\Integrity\Jobs;

use App\Common\Config\Config;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\ChainVerificationService;
use App\Modules\Integrity\ReviewList;
use App\Modules\Integrity\SealableList;
use App\Modules\Integrity\UnsealedDocumentClassifier;
use App\Modules\Notifications\NotificationService;
use App\Modules\System\SystemAuditService;

/**
 * Seals the documents the newest Integrity Check sorted as sealable, after sorting each one again now.
 *
 * The check's list is only a starting point: a document that changed since the check (edited row, new entry, a seal
 * that appeared or disappeared) is sorted again, on rows locked until it is sealed, and skipped unless it is still in a
 * sealable group.
 *
 * In review mode it seals the review documents the admin selected in the review modal: only ids still on that check's
 * review list, and only while their chain verifies (a review document is sealed by the admin's decision, not its group).
 */
class SealUnsealedJob
{
    public const MODE_SEALABLE = 'sealable';
    public const MODE_REVIEW = 'review';

    /**
     * Remember which check's list to seal, who asked (to notify them) and, in review mode, the selected documents;
     * the PIN was checked in the request.
     */
    public function __construct(private string $checkId, private int $userId, private string $mode = self::MODE_SEALABLE, private array $selectedIds = [])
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

        $review = $this->mode === self::MODE_REVIEW;
        // Accepted documents (id => tracking code) and those that already carried every seal
        $accepted = [];
        $alreadySealed = [];
        try {
            $context = UnsealedDocumentClassifier::context();
            // Judged again on the rows sealIf locks, so what is accepted is exactly what gets sealed
            $stats = ChainSealService::sealIf($documentIds, function (array $document, array $logs) use ($review, $context, &$accepted, &$alreadySealed): bool {
                if ($logs !== [] && !UnsealedDocumentClassifier::needsClassification($document, $logs)) {
                    $alreadySealed[] = (int) $document['id'];
                    return false;
                }
                $ok = $review ? self::stillVerifiable($document, $logs) : self::stillSealable($document, $logs, $context);
                if ($ok) {
                    $accepted[(int) $document['id']] = $document['tracking_code'];
                }

                return $ok;
            });
        } catch (\Throwable $e) {
            // Batches already committed stay sealed; the queue lists the job under Failed Jobs, the requester hears it here.
            // Review documents go back to the list (a document that was sealed is no longer missing a seal at the next check).
            if ($review) {
                ReviewList::settle($this->checkId, $documentIds, []);
            } else {
                SealableList::settle($this->checkId, []);
            }
            $this->notify('Sealing failed', 'Sealing stopped with an error: ' . $e->getMessage() . '. Nothing after the failed batch was sealed. Run the Integrity Check again to see what is left.', 'error');
            throw $e;
        }
        $refusedCodes = array_column($stats['refused'], 0);
        $skipped = $stats['skipped'] - count($alreadySealed);
        // Sealed now or before: they leave the list; skipped or refused ones stay (review: come back)
        $sealedIds = array_merge(array_keys(array_diff($accepted, $refusedCodes)), $alreadySealed);
        if ($review) {
            ReviewList::settle($this->checkId, $documentIds, $sealedIds);
        } else {
            SealableList::settle($this->checkId, $sealedIds);
        }

        SystemAuditService::record('chain_seals_written', [
            'database' => (string) Config::get('database', 'dbname', ''),
            'source' => $review ? 'system_overview_review' : 'system_overview',
            'check_id' => $this->checkId,
            'user_id' => $this->userId,
            'documents_sealed' => $stats['documents_sealed'],
            'entries_sealed' => $stats['entries_sealed'],
            'skipped' => $skipped,
            'already_sealed' => count($alreadySealed),
            'refused_documents' => $refusedCodes,
        ] + ($review ? ['document_ids' => $documentIds] : []));

        $refused = $refusedCodes === [] ? '' : ' Refused while sealing: ' . implode(', ', $refusedCodes) . '.';
        $this->notify(
            'Sealing finished',
            "{$stats['documents_sealed']} document(s) sealed, " . count($alreadySealed) . " already sealed, {$skipped} skipped (" . ($review ? 'changed or no longer verifiable' : 'changed since the check') . ").{$refused} Run the Integrity Check again to confirm.",
            $skipped > 0 || $refusedCodes !== [] ? 'warning' : 'success'
        );
    }

    /**
     * The job waited too long in the queue: give its documents back to the list they came from and tell the requester.
     */
    public function expire(string $reason): void
    {
        if ($this->mode === self::MODE_REVIEW) {
            ReviewList::settle($this->checkId, $this->selectedIds, []);
        } else {
            SealableList::settle($this->checkId, []);
        }
        $this->notify('Sealing not started', "The sealing did not run: {$reason}", 'warning');
    }

    /**
     * The ids to seal: the newest check's sealable list, or in review mode the selected ids still on its review list;
     * null when the list is missing or belongs to another check.
     */
    private function listedDocumentIds(): ?array
    {
        if ($this->mode === self::MODE_REVIEW) {
            // Pending ids included: the request marked this job's documents pending
            $reviewIds = ReviewList::allIds($this->checkId);

            return $reviewIds === null ? null : array_values(array_intersect($reviewIds, array_map('intval', $this->selectedIds)));
        }

        return SealableList::current($this->checkId)['document_ids'] ?? null;
    }

    /**
     * Whether a selected review document still misses a seal and its chain still verifies.
     */
    private static function stillVerifiable(array $document, array $logs): bool
    {
        return UnsealedDocumentClassifier::needsClassification($document, $logs)
            && ChainVerificationService::verifyChain($document, $logs, true) === null;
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
            // Linked to System Overview, which refreshes itself when a notification linking to it arrives
            (new NotificationService())->notifyUser($this->userId, $title, $message, $type, '/system-overview', 'Open System Overview');
        } catch (\Throwable $e) {
            error_log("Sealing for check {$this->checkId}: could not notify user {$this->userId}: " . $e->getMessage());
        }
    }
}
