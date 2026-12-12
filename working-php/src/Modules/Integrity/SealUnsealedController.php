<?php

namespace App\Modules\Integrity;

use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use App\Modules\Integrity\Jobs\SealUnsealedJob;
use App\Modules\System\QueueService;
use App\Modules\Users\PinConfirmationService;

/**
 * Sealing from System Overview: all sealable documents of the newest Integrity Check, or selected review documents
 * (both queued), and the paged review list behind the review modal.
 */
class SealUnsealedController
{
    // Review documents per page of the review modal
    private const REVIEW_PAGE_SIZE = 25;

    /**
     * Check the PIN and that the check is the newest, then queue the seal job for that check's list.
     */
    public function sealUnsealed()
    {
        $userId = (int) $_SESSION['user_id'];
        $checkId = is_string($_POST['check_id'] ?? null) ? $_POST['check_id'] : '';

        // Sealing makes data trusted from now on, so the admin proves who they are
        $refusal = PinConfirmationService::refusal($userId, $_POST['pin'] ?? '', 'ADMIN: Seal unsealed documents|' . $checkId);
        if ($refusal !== null) {
            $this->back('error', $refusal);
        }
        $documentIds = $checkId === '' ? null : $this->newestCheckDocumentIds($checkId);
        if ($documentIds === null) {
            $this->back('error', 'The integrity check result is out of date. Run the Integrity Check again.');
        }
        if ($documentIds === []) {
            $this->back('error', 'The newest Integrity Check found nothing to seal.');
        }

        // The job gets only the check and the requester: the PIN never leaves this request
        (new QueueService())->dispatch(SealUnsealedJob::class, [$checkId, $userId]);

        $this->back('success', 'Sealing started. You will be notified when it finishes.');
    }

    /**
     * One page of the newest check's review documents as JSON (25 per page); 409 when the check is not the newest.
     */
    public function reviewDocuments()
    {
        header('Content-Type: application/json');
        $checkId = is_string($_GET['check_id'] ?? null) ? $_GET['check_id'] : '';
        $documents = $checkId === '' ? null : $this->newestCheckReviewDocuments($checkId);
        if ($documents === null) {
            http_response_code(409);
            echo json_encode(['error' => 'The integrity check result is out of date. Run the Integrity Check again.']);
            exit;
        }

        $total = count($documents);
        $lastPage = max(1, (int) ceil($total / self::REVIEW_PAGE_SIZE));
        $page = min($lastPage, max(1, (int) ($_GET['page'] ?? 1)));
        $rows = array_slice($documents, ($page - 1) * self::REVIEW_PAGE_SIZE, self::REVIEW_PAGE_SIZE);

        echo json_encode([
            'check_id' => $checkId,
            'total' => $total,
            'page' => $page,
            'per_page' => self::REVIEW_PAGE_SIZE,
            'documents' => array_map(fn (array $row) => ['id' => (int) $row[0], 'tracking_code' => (string) $row[1], 'reason' => (string) $row[2]], $rows),
        ]);
        exit;
    }

    /**
     * Check the PIN and the check, then queue the seal job for the selected review documents (or all of them).
     */
    public function sealReview()
    {
        $userId = (int) $_SESSION['user_id'];
        $checkId = is_string($_POST['check_id'] ?? null) ? $_POST['check_id'] : '';

        $refusal = PinConfirmationService::refusal($userId, $_POST['pin'] ?? '', 'ADMIN: Seal review documents|' . $checkId);
        if ($refusal !== null) {
            $this->back('error', $refusal);
        }
        $documents = $checkId === '' ? null : $this->newestCheckReviewDocuments($checkId);
        if ($documents === null) {
            $this->back('error', 'The integrity check result is out of date. Run the Integrity Check again.');
        }

        // Only ids on this check's review list are kept: "all" and the selection are both resolved here, never trusted from the form
        $reviewIds = array_map(fn (array $row) => (int) $row[0], $documents);
        if (($_POST['scope'] ?? '') === 'all') {
            $ids = $reviewIds;
        } else {
            // One comma-separated field: separate document_ids[] inputs would hit PHP's max_input_vars (1000) on a large
            // selection and silently drop everything after it, the PIN included
            $posted = is_string($_POST['document_ids'] ?? null) ? array_map('intval', explode(',', $_POST['document_ids'])) : [];
            $ids = array_values(array_intersect($reviewIds, $posted));
        }
        if ($ids === []) {
            $this->back('error', 'Select at least one document to seal.');
        }

        (new QueueService())->dispatch(SealUnsealedJob::class, [$checkId, $userId, SealUnsealedJob::MODE_REVIEW, $ids]);
        $this->back('success', 'Sealing ' . count($ids) . ' review document(s) started. You will be notified when it finishes.');
    }

    /**
     * The review documents ([id, tracking code, reason]) of the given check, or null when it is not the newest check.
     */
    private function newestCheckReviewDocuments(string $checkId): ?array
    {
        $path = IntegrityCheckJob::reviewPath();
        $list = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($list) || ($list['check_id'] ?? null) !== $checkId) {
            return null;
        }

        return (array) ($list['documents'] ?? []);
    }

    /**
     * The sealable document ids of the given check, or null when it is not the check the current list came from.
     */
    private function newestCheckDocumentIds(string $checkId): ?array
    {
        $path = IntegrityCheckJob::sealablePath();
        $list = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($list) || ($list['check_id'] ?? null) !== $checkId) {
            return null;
        }

        return (array) ($list['document_ids'] ?? []);
    }

    /**
     * Flash a message and return to System Overview.
     */
    private function back(string $type, string $message): never
    {
        $_SESSION[$type] = $message;
        header('Location: /system-overview');
        exit;
    }
}
