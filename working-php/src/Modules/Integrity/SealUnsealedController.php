<?php

namespace App\Modules\Integrity;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use App\Modules\Integrity\Jobs\SealUnsealedJob;
use App\Modules\System\SystemAuditService;
use App\Modules\Users\PinConfirmationService;

/**
 * Sealing from System Overview: all sealable documents of the newest Integrity Check (queued), or one review document.
 */
class SealUnsealedController
{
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
        $payload = json_encode(['class' => SealUnsealedJob::class, 'data' => [$checkId, $userId]]);
        Database::getInstance()->query("INSERT INTO jobs (queue, payload, attempts, available_at, created_at) VALUES ('default', :payload, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())", [
            'payload' => $payload,
        ]);

        $this->back('success', 'Sealing started. You will be notified when it finishes.');
    }

    /**
     * Check the PIN, then seal one document (a review case the admin has looked at); its chain is still verified first.
     */
    public function sealDocument($trackingCode)
    {
        $userId = (int) $_SESSION['user_id'];
        $trackingCode = (string) $trackingCode;

        $refusal = PinConfirmationService::refusal($userId, $_POST['pin'] ?? '', 'ADMIN: Seal document|' . $trackingCode);
        if ($refusal !== null) {
            $this->back('error', $refusal);
        }

        $documentId = Database::getInstance()->query('SELECT id FROM documents WHERE tracking_code = :code', [':code' => $trackingCode])->fetchColumn();
        if ($documentId === false) {
            $this->back('error', "{$trackingCode} was not sealed: no such document.");
        }

        $stats = ChainSealService::sealExisting(false, [(int) $documentId], true, true);
        SystemAuditService::record('chain_seals_written', [
            'database' => (string) Config::get('database', 'dbname', ''),
            'source' => 'system_overview_review',
            'tracking_code' => $trackingCode,
            'user_id' => $userId,
            'documents_sealed' => $stats['documents_sealed'],
            'entries_sealed' => $stats['entries_sealed'],
            'refused_documents' => array_column($stats['refused'], 0),
        ]);

        if ($stats['refused'] !== []) {
            $this->back('error', "{$trackingCode} was not sealed: {$stats['refused'][0][1]}");
        }
        $this->back('success', "{$trackingCode} sealed. Run the Integrity Check again to confirm.");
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
