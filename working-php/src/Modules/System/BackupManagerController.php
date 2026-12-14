<?php

namespace App\Modules\System;

use App\Modules\Users\PinConfirmationService;

class BackupManagerController
{
    public function index()
    {
        $backupDir = BackupService::directory();
        if (!is_dir($backupDir)) {
            mkdir($backupDir, 0777, true);
        }

        $files = array_diff(scandir($backupDir), ['.', '..']);
        $backups = [];

        $search = $_GET['search'] ?? null;

        foreach ($files as $file) {
            if (pathinfo($file, PATHINFO_EXTENSION) === 'zip') {
                $filePath = $backupDir . '/' . $file;
                $lastModified = date('M d, Y, h:i A', filemtime($filePath));
                
                if ($search && !str_contains(strtolower($file), strtolower($search)) && !str_contains(strtolower($lastModified), strtolower($search))) {
                    continue;
                }

                $backups[] = [
                    'file_path' => $filePath,
                    'file_name' => $file,
                    'file_size' => $this->humanReadableSize(filesize($filePath)),
                    'last_modified_raw' => filemtime($filePath),
                    'last_modified' => $lastModified,
                ];
            }
        }

        usort($backups, function ($a, $b) {
            return $b['last_modified_raw'] <=> $a['last_modified_raw'];
        });

        if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode($backups);
            exit;
        }

        // Without a backup password no backup can be written, so the page says why and disables Create
        $passwordMissing = BackupService::password() === '';

        require BASE_PATH . '/src/Views/admin/backups.php';
    }

    public function create()
    {
        $this->refuseWithoutPassword();

        (new QueueService())->dispatch(\App\Modules\System\Jobs\CreateBackupJob::class);

        SystemAuditService::record('backup_requested', ['user_id' => (int) $_SESSION['user_id']]);
        $_SESSION['success'] = 'Backup has been queued and will be created in the background.';
        header('Location: /system/backups');
        exit;
    }

    /**
     * The backup file name of a request address: the views write it with urlencode() (a space becomes "+", "+" becomes
     * "%2B"), so it is decoded the same way, and only the last path segment is used.
     */
    private function safeFileName(string $fileName): string
    {
        // A decoded NUL byte would end the name early in file functions: such a name matches no backup
        return basename(str_replace("\0", '', urldecode($fileName)));
    }

    public function download($fileName)
    {
        $safeFileName = $this->safeFileName($fileName);

        // A backup holds the whole database, so the admin proves who they are before it leaves the server
        if (!$this->confirmedWithPin('Download backup', $safeFileName)) {
            header('Location: /system/backups');
            exit;
        }

        // Record the download, then send the file
        $filePath = BackupService::directory() . '/' . $safeFileName;
        SystemAuditService::record('backup_downloaded', ['file' => $safeFileName, 'user_id' => (int) $_SESSION['user_id']]);
        header('Content-Description: File Transfer');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($filePath) . '"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . filesize($filePath));
        readfile($filePath);
        exit;
    }

    public function delete($fileName)
    {
        $safeFileName = $this->safeFileName($fileName);

        // Deleting a backup can destroy the only copy of past data, so the admin proves who they are
        if (!$this->confirmedWithPin('Delete backup', $safeFileName)) {
            header('Location: /system/backups');
            exit;
        }

        // Only a backup that was really removed is reported and recorded as deleted
        if (!@unlink(BackupService::directory() . '/' . $safeFileName)) {
            $_SESSION['error'] = "Backup {$safeFileName} could not be deleted.";
            header('Location: /system/backups');
            exit;
        }
        SystemAuditService::record('backup_deleted', ['file' => $safeFileName, 'user_id' => (int) $_SESSION['user_id']]);
        $_SESSION['success'] = "Backup {$safeFileName} deleted.";

        header('Location: /system/backups');
        exit;
    }

    public function restore($fileName)
    {
        $safeFileName = $this->safeFileName($fileName);

        // A restore first backs up the current database, which needs the password; checked before the PIN is used
        $this->refuseWithoutPassword();

        // A restore replaces the whole database, so the admin proves who they are
        if (!$this->confirmedWithPin('Restore backup', $safeFileName)) {
            header('Location: /system/backups');
            exit;
        }

        // The job knows who asked, so it can notify them when the restore has finished
        $userId = (int) $_SESSION['user_id'];
        SystemAuditService::record('backup_restore_requested', ['file' => $safeFileName, 'user_id' => $userId]);
        (new QueueService())->dispatch(\App\Modules\System\Jobs\RestoreBackupJob::class, [$safeFileName, $userId]);

        $_SESSION['success'] = 'Restore job has been queued. The current database is backed up first, and you will be notified when the restore finishes.';
        header('Location: /system/backups');
        exit;
    }

    /**
     * Send the admin back with the reason when no backup password is configured; nothing is queued or recorded.
     */
    private function refuseWithoutPassword(): void
    {
        if (BackupService::password() !== '') {
            return;
        }

        $_SESSION['error'] = BackupService::PASSWORD_MISSING_MESSAGE;
        header('Location: /system/backups');
        exit;
    }

    /**
     * Check that the backup exists and that the admin entered their Security PIN.
     *
     * The PIN is proved the same way as for any signed action: it must unlock the admin's signing key.
     * Wrong PINs count toward the PIN lockout. On refusal a flash error is set and false is returned.
     */
    private function confirmedWithPin(string $action, string $safeFileName): bool
    {
        // Nothing to act on
        if ($safeFileName === '' || !is_file(BackupService::directory() . '/' . $safeFileName)) {
            $_SESSION['error'] = 'That backup file does not exist.';
            return false;
        }

        // The shared check refuses a missing or wrong PIN and counts wrong ones toward the lockout
        $refusal = PinConfirmationService::refusal((int) $_SESSION['user_id'], $_POST['pin'] ?? '', "ADMIN: {$action}|" . hash('sha256', $safeFileName));
        if ($refusal !== null) {
            $_SESSION['error'] = $refusal;
            return false;
        }

        return true;
    }

    private function humanReadableSize($bytes, $decimals = 2) {
        $size = array('B','kB','MB','GB','TB','PB','EB','ZB','YB');
        $factor = floor((strlen($bytes) - 1) / 3);
        return sprintf("%.{$decimals}f", $bytes / pow(1024, $factor)) . @$size[$factor];
    }
}
