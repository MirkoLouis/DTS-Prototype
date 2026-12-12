<?php

namespace App\Modules\Integrity;

use App\Modules\Users\PinConfirmationService;

/**
 * Export chain heads on System Overview: the admin confirms with the Security PIN and downloads the zip.
 */
class ChainHeadExportController
{
    /**
     * Check the PIN, build the export and stream it; a refused PIN returns to System Overview with the reason.
     */
    public function export()
    {
        $userId = (int) $_SESSION['user_id'];

        // Evidence leaves the server, so the admin proves who they are, the same way as for downloading a backup
        $refusal = PinConfirmationService::refusal($userId, $_POST['pin'] ?? '', 'ADMIN: Export chain heads|' . date('Y-m-d'));
        if ($refusal !== null) {
            $_SESSION['error'] = $refusal;
            header('Location: /system-overview');
            exit;
        }

        $export = ChainHeadExportService::export($userId);
        try {
            header('Content-Description: File Transfer');
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $export['download_name'] . '"');
            header('Expires: 0');
            header('Cache-Control: no-store');
            header('Content-Length: ' . filesize($export['path']));
            readfile($export['path']);
        } finally {
            @unlink($export['path']);
        }
        exit;
    }
}
