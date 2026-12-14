<?php

namespace App\Modules\System\Jobs;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Common\Database\MysqlCli;
use App\Modules\System\BackupService;

class CreateBackupJob
{
    /**
     * @param string $label  optional word placed in the file name, e.g. "pre-restore" for the backup a restore makes first
     * @param bool   $expire whether old backups are removed afterwards; a restore turns this off, because the backup
     *                       it is about to restore may itself be older than the age limit
     */
    public function __construct(private string $label = '', private bool $expire = true)
    {
    }

    /**
     * Dump the database into a zip in the backup folder, then expire backups past the age limit.
     *
     * @return string file name of the backup zip
     * @throws \RuntimeException when BACKUP_PASSWORD is empty or the dump fails; no backup file is left behind
     */
    public function handle(): string
    {
        // Checked before anything is dumped, so no plain copy of the database is ever written
        $password = BackupService::requirePassword();

        ini_set('memory_limit', '2G');
        set_time_limit(BackupService::JOB_TIME_LIMIT_SECONDS);

        // A job that was killed cannot clean up after itself, so the next one clears it once no running job holds it
        BackupService::clearAbandonedWorkingDirectories(time());

        $database = (string) Config::get('database', 'dbname');
        $backupDir = BackupService::directory();
        $docCount = (int) (Database::getInstance()->query("SELECT COUNT(*) as count FROM documents")->fetch()['count'] ?? 0);

        // One moment for the file name and the manifest; the manifest is built before the dump, so a missing VERSION file stops the backup early
        $now = new \DateTimeImmutable();
        $manifest = BackupService::manifest($database, $now);
        $filename = BackupService::fileName($database, $docCount, $now, $this->label);
        $workingDir = BackupService::workingDirectory();
        $filePath = $workingDir . '/' . $filename;
        $zipPath = $backupDir . '/' . $filename . '.zip';

        // A failed dump or a failed archive leaves no file that could be mistaken for a backup
        try {
            MysqlCli::run('mysqldump', $this->dumpArguments($database), null, $filePath);
            BackupService::archive($filePath, $zipPath, $password, $manifest);
        } finally {
            // The plain SQL file is only an intermediate step, whether or not the backup succeeded
            BackupService::removeWorkingDirectory($workingDir);
        }

        // Remove backups past the age limit; the newest one always stays
        if ($this->expire) {
            BackupService::expire($backupDir, (int) Config::get('app', 'backup_keep_days', 14), time());
        }

        return $filename . '.zip';
    }

    /**
     * mysqldump arguments: one consistent snapshot, without the tables that belong to the running server.
     * Tests override this to make the dump fail.
     *
     * @return string[]
     */
    protected function dumpArguments(string $database): array
    {
        $arguments = ['--single-transaction', '--quick'];
        foreach (BackupService::EXCLUDED_TABLES as $table) {
            $arguments[] = "--ignore-table={$database}.{$table}";
        }

        return $arguments;
    }
}
