<?php

namespace Tests\Workflow;

use App\Common\Config\AppVersion;
use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Modules\System\BackupService;
use App\Modules\System\Jobs\CreateBackupJob;
use App\Modules\System\Jobs\RestoreBackupJob;
use Tests\Support\Fixtures;
use Tests\Support\TestFiles;
use Tests\TestCase;

/**
 * Backups: where they are stored, what they are called, what they leave out, and when they expire.
 */
class BackupServiceTest extends TestCase
{
    private const DAY = 86400;
    private const NOW = 1_800_000_000;

    // Start every test with an empty test backup folder
    protected function setUp(): void
    {
        parent::setUp();
        foreach (glob(BackupService::directory() . '/*') ?: [] as $file) {
            unlink($file);
        }
        $this->emptyTemporaryRoot();
    }

    // Remove every working folder left in the test temporary root, dot-files and nested folders included
    private function emptyTemporaryRoot(): void
    {
        foreach (glob(Config::testPath('temp') . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
            BackupService::removeWorkingDirectory($folder);
        }
    }

    // Working folders currently in the test temporary root
    private function workingFolders(): array
    {
        return glob(Config::testPath('temp') . '/*', GLOB_ONLYDIR) ?: [];
    }

    // Names of files in the backup folder that are not finished zips
    private function nonZipFiles(): array
    {
        return array_values(array_filter(
            array_map('basename', glob(BackupService::directory() . '/*') ?: []),
            fn($name) => !str_ends_with($name, '.zip')
        ));
    }

    // Create an empty zip file aged the given number of days
    private function agedBackup(string $directory, string $name, int $days): string
    {
        $path = "{$directory}/{$name}.zip";
        touch($path, self::NOW - $days * self::DAY);

        return basename($path);
    }

    // The SQL text inside a backup zip
    private function sqlOf(string $zipName): string
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open(BackupService::directory() . '/' . $zipName));
        $zip->setPassword((string) Config::get('app', 'backup_password', ''));
        $sql = (string) $zip->getFromIndex(0);
        $zip->close();

        return $sql;
    }

    // Under the test suite, backups go to the .test folder
    public function test_backups_use_the_test_folder_when_testing(): void
    {
        $this->assertSame(Config::testPath('backups'), BackupService::directory());
        $this->assertDirectoryExists(BackupService::directory());
    }

    // The file name starts with the database it was taken from
    public function test_file_name_carries_the_database_name(): void
    {
        $at = new \DateTimeImmutable('2026-03-05 08:15:30');

        $this->assertSame('deped_dts_test_2026_03_05_081530_12.sql', BackupService::fileName('deped_dts_test', 12, $at));

        // A label names the kind of backup, and only safe file-name characters survive
        $this->assertSame('deped_dts_test_pre-restore_2026_03_05_081530_12.sql', BackupService::fileName('deped_dts_test', 12, $at, 'pre-restore'));
        $this->assertSame('deped_dts_test_evil_2026_03_05_081530_12.sql', BackupService::fileName('deped_dts_test', 12, $at, '../evil'));
    }

    // Backups older than the limit are deleted; the newest is kept, and so are those inside the limit
    public function test_backups_older_than_the_limit_are_deleted_except_the_newest(): void
    {
        $dir = TestFiles::dir('expire');
        $twenty = $this->agedBackup($dir, 'twenty', 20);
        $fifteen = $this->agedBackup($dir, 'fifteen', 15);
        $thirteen = $this->agedBackup($dir, 'thirteen', 13);
        $one = $this->agedBackup($dir, 'one', 1);

        $deleted = BackupService::expire($dir, 14, self::NOW);
        sort($deleted);

        $this->assertSame([$fifteen, $twenty], $deleted);
        $this->assertFileExists("{$dir}/{$thirteen}");
        $this->assertFileExists("{$dir}/{$one}");
    }

    // The only backup is kept even when it is older than the limit, so one always exists
    public function test_the_only_backup_is_kept_even_when_it_is_old(): void
    {
        $dir = TestFiles::dir('expire-one');
        $only = $this->agedBackup($dir, 'only', 40);

        $this->assertSame([], BackupService::expire($dir, 14, self::NOW));
        $this->assertFileExists("{$dir}/{$only}");
    }

    // A limit of zero days turns expiry off
    public function test_zero_days_disables_expiry(): void
    {
        $dir = TestFiles::dir('expire-off');
        $this->agedBackup($dir, 'old', 400);
        $this->agedBackup($dir, 'new', 1);

        $this->assertSame([], BackupService::expire($dir, 0, self::NOW));
        $this->assertCount(2, glob("{$dir}/*.zip"));
    }

    // Archiving a dump gives a zip holding that one file
    public function test_archive_zips_the_dump(): void
    {
        $dir = TestFiles::dir('archive');
        file_put_contents("{$dir}/dump.sql", "SELECT 1;\n");
        BackupService::archive("{$dir}/dump.sql", "{$dir}/dump.sql.zip");

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open("{$dir}/dump.sql.zip"));
        $this->assertSame('dump.sql', $zip->getNameIndex(0));
        $this->assertSame("SELECT 1;\n", $zip->getFromIndex(0));
        $zip->close();
    }

    // An archive that cannot be written throws and leaves no zip behind
    public function test_archive_failure_throws_and_leaves_no_zip(): void
    {
        $dir = TestFiles::dir('archive-fail');

        // The dump to archive does not exist, so the zip cannot be completed
        try {
            BackupService::archive("{$dir}/missing.sql", "{$dir}/missing.sql.zip");
            $this->fail('Archiving a missing dump did not throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('backup archive', $e->getMessage());
        }

        $this->assertFileDoesNotExist("{$dir}/missing.sql.zip");
    }

    // A backup holds the documents and their logs, and leaves the queue and cache tables out
    public function test_backup_excludes_queue_and_cache_tables(): void
    {
        Fixtures::submit();
        $zipName = (new CreateBackupJob())->handle();

        $this->assertStringStartsWith('deped_dts_test_', $zipName);
        $this->assertFileExists(BackupService::directory() . '/' . $zipName);

        $sql = $this->sqlOf($zipName);
        $this->assertStringContainsString('CREATE TABLE `documents`', $sql);
        $this->assertStringContainsString('CREATE TABLE `document_logs`', $sql);
        foreach (BackupService::EXCLUDED_TABLES as $table) {
            $this->assertStringNotContainsString("CREATE TABLE `{$table}`", $sql);
        }
        $this->assertStringNotContainsString('mysqldump:', $sql);
    }

    // Restoring a backup brings deleted data back and does not touch the job queue
    public function test_restore_brings_back_deleted_data_and_leaves_the_queue_alone(): void
    {
        // Back up one document, then lose it and queue a job
        $document = Fixtures::submit();
        $zipName = (new CreateBackupJob())->handle();
        $db = Database::getInstance();
        $db->query('DELETE FROM document_logs WHERE document_id = :id', [':id' => $document['id']]);
        $db->query('DELETE FROM documents WHERE id = :id', [':id' => $document['id']]);
        $db->query("INSERT INTO jobs (queue, payload, attempts, available_at, created_at) VALUES ('default', '{}', 0, 0, 0)");

        (new RestoreBackupJob($zipName))->handle();

        // The document and its log are back; the queued job is still there
        $this->assertNotFalse($db->query('SELECT 1 FROM documents WHERE tracking_code = :c', [':c' => $document['tracking_code']])->fetch());
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) c FROM document_logs WHERE document_id = :id', [':id' => $document['id']])->fetch()['c']);
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) c FROM jobs')->fetch()['c']);
    }

    // A new backup removes backups past the age limit from the backup folder
    public function test_new_backup_expires_old_ones(): void
    {
        $old = $this->agedBackup(BackupService::directory(), 'deped_dts_test_old', 30);
        touch(BackupService::directory() . '/' . $old, time() - 30 * self::DAY);

        $zipName = (new CreateBackupJob())->handle();

        $this->assertFileDoesNotExist(BackupService::directory() . '/' . $old);
        $this->assertFileExists(BackupService::directory() . '/' . $zipName);
    }

    // A dump that fails leaves neither an SQL file nor a zip that could be mistaken for a backup
    public function test_failed_dump_leaves_no_backup_file(): void
    {
        // A backup job whose dump is given an option mysqldump rejects
        $job = new class extends CreateBackupJob {
            protected function dumpArguments(string $database): array
            {
                return ['--no-such-option'];
            }
        };

        try {
            $job->handle();
            $this->fail('A failing dump did not throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('mysqldump failed', $e->getMessage());
        }

        $this->assertSame([], glob(BackupService::directory() . '/*') ?: []);
        $this->assertSame([], $this->workingFolders());
    }

    // A successful backup leaves only the zip in the backup folder and no working folder
    public function test_backup_job_leaves_only_a_zip_and_no_working_folder(): void
    {
        $name = (new CreateBackupJob())->handle();

        $this->assertSame([$name], array_map('basename', glob(BackupService::directory() . '/*') ?: []));
        $this->assertSame([], $this->nonZipFiles());
        $this->assertSame([], $this->workingFolders());
    }

    // The temporary root is under the test folder when testing
    public function test_temporary_root_uses_the_test_folder_when_testing(): void
    {
        $this->assertSame(Config::testPath('temp'), BackupService::temporaryRoot());
        $this->assertDirectoryExists(BackupService::temporaryRoot());
    }

    // Each call gives a new folder inside the temporary root
    public function test_working_directories_are_distinct_and_inside_the_temporary_root(): void
    {
        $first = BackupService::workingDirectory();
        $second = BackupService::workingDirectory();

        $this->assertNotSame($first, $second);
        $this->assertDirectoryExists($first);
        $this->assertDirectoryExists($second);
        $this->assertSame(Config::testPath('temp'), dirname($first));
        $this->assertSame(Config::testPath('temp'), dirname($second));
    }

    // Removing a working folder deletes its files and the folder
    public function test_remove_working_directory_deletes_folder_and_files(): void
    {
        $folder = BackupService::workingDirectory();
        file_put_contents("{$folder}/dump.sql", 'x');

        BackupService::removeWorkingDirectory($folder);

        $this->assertDirectoryDoesNotExist($folder);
    }

    // A folder outside the temporary root is never removed
    public function test_remove_working_directory_refuses_a_folder_outside_the_temporary_root(): void
    {
        $outside = BackupService::directory() . '/outside';
        mkdir($outside);
        file_put_contents("{$outside}/keep.sql", 'x');

        BackupService::removeWorkingDirectory($outside);
        BackupService::removeWorkingDirectory(Config::testPath('temp'));
        BackupService::removeWorkingDirectory(Config::testPath('temp') . '/../backups/outside');

        $this->assertFileExists("{$outside}/keep.sql");
        $this->assertDirectoryExists(Config::testPath('temp'));
        unlink("{$outside}/keep.sql");
        rmdir($outside);
    }

    // A folder with a dot-file and a nested folder is removed completely
    public function test_remove_working_directory_deletes_dot_files_and_nested_folders(): void
    {
        $folder = BackupService::workingDirectory();
        file_put_contents("{$folder}/.hidden", 'x');
        mkdir("{$folder}/nested/deeper", 0700, true);
        file_put_contents("{$folder}/nested/deeper/file.sql", 'x');

        BackupService::removeWorkingDirectory($folder);

        $this->assertDirectoryDoesNotExist($folder);
    }

    // A symbolic link inside a working folder is unlinked, never followed
    public function test_remove_working_directory_does_not_follow_symbolic_links(): void
    {
        $outside = BackupService::directory() . '/linked-target';
        mkdir($outside);
        file_put_contents("{$outside}/keep.txt", 'x');
        $folder = BackupService::workingDirectory();
        symlink($outside, "{$folder}/link");

        BackupService::removeWorkingDirectory($folder);

        $this->assertDirectoryDoesNotExist($folder);
        $this->assertFileExists("{$outside}/keep.txt");
        unlink("{$outside}/keep.txt");
        rmdir($outside);
    }

    // Make a working folder as a killed job leaves it: a lock file nobody holds, and an old modification time
    private function abandonedFolder(int $ageSeconds): string
    {
        $folder = BackupService::temporaryRoot() . '/' . bin2hex(random_bytes(8));
        mkdir($folder, 0700);
        file_put_contents("{$folder}/.lock", '');
        file_put_contents("{$folder}/dump.sql", 'x');
        touch($folder, self::NOW - $ageSeconds);

        return $folder;
    }

    // A folder held by a running job is kept however old it is
    public function test_a_held_working_directory_is_kept_however_old(): void
    {
        $held = BackupService::workingDirectory();
        touch($held, self::NOW - 10 * self::DAY);

        $removed = BackupService::clearAbandonedWorkingDirectories(self::NOW);

        $this->assertSame([], $removed);
        $this->assertDirectoryExists($held);
        $this->assertFileExists("{$held}/.lock");
    }

    // A folder nobody holds and past the grace period is removed
    public function test_an_unheld_old_working_directory_is_removed(): void
    {
        $abandoned = $this->abandonedFolder(BackupService::WORKING_DIRECTORY_GRACE_SECONDS + 10);
        $held = BackupService::workingDirectory();
        touch($held, self::NOW - 10 * self::DAY);

        $removed = BackupService::clearAbandonedWorkingDirectories(self::NOW);

        $this->assertSame([basename($abandoned)], $removed);
        $this->assertDirectoryDoesNotExist($abandoned);
        $this->assertDirectoryExists($held);
    }

    // A folder without a lock file counts as not held
    public function test_a_working_directory_without_a_lock_file_is_removed_when_old(): void
    {
        $abandoned = $this->abandonedFolder(BackupService::WORKING_DIRECTORY_GRACE_SECONDS + 10);
        unlink("{$abandoned}/.lock");

        $this->assertSame([basename($abandoned)], BackupService::clearAbandonedWorkingDirectories(self::NOW));
    }

    // A fresh unheld folder may belong to a job between mkdir and taking its lock, so it stays
    public function test_a_fresh_unheld_working_directory_is_kept(): void
    {
        $fresh = $this->abandonedFolder(BackupService::WORKING_DIRECTORY_GRACE_SECONDS - 10);

        $removed = BackupService::clearAbandonedWorkingDirectories(self::NOW);

        $this->assertSame([], $removed);
        $this->assertDirectoryExists($fresh);
    }

    // A backup run clears working folders a killed job left behind
    public function test_backup_job_clears_abandoned_working_directories(): void
    {
        $old = $this->abandonedFolder(0);
        touch($old, time() - BackupService::WORKING_DIRECTORY_GRACE_SECONDS - 60);

        (new CreateBackupJob())->handle();

        $this->assertDirectoryDoesNotExist($old);
    }

    // Write a small dump and archive it, optionally encrypted and with a manifest; returns [directory, zip path]
    private function archived(string $password, string $entryName = 'dump.sql', ?array $manifest = null): array
    {
        $dir = TestFiles::dir('encrypt');
        file_put_contents("{$dir}/{$entryName}", "SELECT 42;\n");
        BackupService::archive("{$dir}/{$entryName}", "{$dir}/backup.zip", $password, $manifest);
        unlink("{$dir}/{$entryName}");

        return [$dir, "{$dir}/backup.zip"];
    }

    // Build a zip by hand from entry name => content, each entry encrypted when a password is given; returns its path
    private function zipWith(array $entries, string $password = ''): string
    {
        $path = TestFiles::dir('crafted') . '/crafted.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE));
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
            if ($password !== '') {
                $zip->setEncryptionName($name, \ZipArchive::EM_AES_256, $password);
            }
        }
        $zip->close();

        return $path;
    }

    // Names of the files in a folder
    private function filesIn(string $dir): array
    {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }

    // Every backup carries a manifest naming the version and formats that wrote it, after the dump
    public function test_backup_carries_a_manifest(): void
    {
        $zipName = (new CreateBackupJob())->handle();
        $zipPath = BackupService::directory() . '/' . $zipName;

        $manifest = BackupService::readManifest($zipPath, BackupService::password());

        $this->assertSame(['app_version', 'log_format', 'chain_seal_format', 'created_at', 'database'], array_keys($manifest));
        $this->assertSame(AppVersion::current(), $manifest['app_version']);
        $this->assertSame(2, $manifest['log_format']);
        $this->assertSame(2, $manifest['chain_seal_format']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+08:00$/', $manifest['created_at']);
        $this->assertSame(Config::get('database', 'dbname'), $manifest['database']);

        // The manifest and the file name carry the same moment
        $this->assertStringContainsString((new \DateTimeImmutable($manifest['created_at']))->format('_Y_m_d_His_'), $zipName);

        // The dump stays the first entry
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $this->assertSame(substr($zipName, 0, -strlen('.zip')), $zip->getNameIndex(0));
        $zip->close();
    }

    // The manifest names the database, so it is encrypted like the dump and unreadable without the password
    public function test_manifest_is_encrypted_with_the_backup(): void
    {
        $zipName = (new CreateBackupJob())->handle();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open(BackupService::directory() . '/' . $zipName));
        $this->assertNotFalse($zip->locateName('manifest.json'));
        $this->assertSame(\ZipArchive::EM_AES_256, $zip->statName('manifest.json')['encryption_method']);
        $this->assertFalse(@$zip->getFromName('manifest.json'));
        $zip->close();
    }

    // An archive made without a manifest reads as having none
    public function test_archive_without_a_manifest_has_none(): void
    {
        [, $zipPath] = $this->archived('correct horse');

        $this->assertNull(BackupService::readManifest($zipPath, 'correct horse'));
    }

    // With a manifest beside the dump, extract takes out the dump and nothing else
    public function test_extract_takes_only_the_dump_when_a_manifest_is_present(): void
    {
        [, $zipPath] = $this->archived('correct horse', 'dump.sql', BackupService::manifest('deped_dts_test', new \DateTimeImmutable()));
        $target = TestFiles::dir('extract-target');

        $this->assertSame("{$target}/dump.sql", BackupService::extract($zipPath, $target, 'correct horse'));
        $this->assertSame(['dump.sql'], $this->filesIn($target));
    }

    // One bare .sql plus at most one bare manifest.json is all a backup may hold; anything else extracts nothing
    public function test_extract_rejects_extra_or_nested_entries(): void
    {
        $cases = [
            'an extra file' => ['dump.sql' => "SELECT 1;\n", 'manifest.json' => '{}', 'extra.txt' => 'x'],
            'a nested manifest' => ['dump.sql' => "SELECT 1;\n", 'sub/manifest.json' => '{}'],
            'two dumps' => ['a.sql' => "SELECT 1;\n", 'b.sql' => "SELECT 2;\n"],
            'a manifest and no dump' => ['manifest.json' => '{}'],
        ];
        foreach ($cases as $case => $entries) {
            $target = TestFiles::dir('extract-target');
            try {
                BackupService::extract($this->zipWith($entries), $target);
                $this->fail("An archive with {$case} was extracted.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('unexpected contents', $e->getMessage(), $case);
            }
            $this->assertSame([], $this->filesIn($target), $case);
        }
    }

    // A manifest that cannot be decrypted names the setting to check
    public function test_manifest_read_with_the_wrong_password_names_the_setting(): void
    {
        [, $zipPath] = $this->archived('a different password', 'dump.sql', BackupService::manifest('deped_dts_test', new \DateTimeImmutable()));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('BACKUP_PASSWORD');
        BackupService::readManifest($zipPath, BackupService::password());
    }

    // A manifest that is too large, not JSON, or not a JSON object reads as invalid, with the reason
    public function test_unreadable_manifest_reads_as_invalid(): void
    {
        $cases = [
            'too large' => str_repeat(' ', BackupService::MANIFEST_MAX_BYTES + 1) . '{}',
            'not JSON' => '{"app_version": ',
            'a list' => '["2.7.22"]',
            'a string' => '"2.7.22"',
            'empty' => '',
        ];
        foreach ($cases as $case => $content) {
            $zipPath = $this->zipWith(['dump.sql' => "SELECT 1;\n", 'manifest.json' => $content], 'correct horse');

            $manifest = BackupService::readManifest($zipPath, 'correct horse');

            $this->assertIsArray($manifest, $case);
            $this->assertArrayHasKey('invalid', $manifest, $case);
            $this->assertNull(BackupService::manifestVersion($manifest), $case);
        }
    }

    // Only a string MAJOR.MINOR.PATCH app_version counts as the backup's version
    public function test_manifest_version_accepts_only_a_valid_version(): void
    {
        $this->assertSame('2.7.22', BackupService::manifestVersion(['app_version' => '2.7.22']));
        foreach ([['app_version' => '2.7'], ['app_version' => 2.7], [], ['invalid' => 'x']] as $manifest) {
            $this->assertNull(BackupService::manifestVersion($manifest), json_encode($manifest));
        }
    }

    // An encrypted archive gives nothing to someone who opens it without the password
    public function test_encrypted_archive_cannot_be_read_without_the_password(): void
    {
        [, $zipPath] = $this->archived('correct horse');

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $this->assertSame(\ZipArchive::EM_AES_256, $zip->statIndex(0)['encryption_method']);
        $this->assertFalse(@$zip->getFromIndex(0));
        $zip->close();
    }

    // With the password, the dump is extracted next to the archive
    public function test_encrypted_archive_extracts_with_the_password(): void
    {
        [$dir, $zipPath] = $this->archived('correct horse');

        $sqlPath = BackupService::extract($zipPath, $dir, 'correct horse');
        $this->assertSame("{$dir}/dump.sql", $sqlPath);
        $this->assertSame("SELECT 42;\n", file_get_contents($sqlPath));
    }

    // The wrong password fails with a message that names the cause, and leaves no file behind
    public function test_wrong_password_fails_with_a_clear_message_and_leaves_no_file(): void
    {
        [$dir, $zipPath] = $this->archived('correct horse');

        try {
            BackupService::extract($zipPath, $dir, 'wrong password');
            $this->fail('Extracting with the wrong password did not throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('BACKUP_PASSWORD', $e->getMessage());
        }

        $this->assertFileDoesNotExist("{$dir}/dump.sql");
    }

    // A backup made before encryption was turned on still restores once a password is set
    public function test_unencrypted_archive_still_extracts_when_a_password_is_set(): void
    {
        [$dir, $zipPath] = $this->archived('');

        $this->assertSame("SELECT 42;\n", file_get_contents(BackupService::extract($zipPath, $dir, 'correct horse')));
    }

    // An archive whose entry would be written outside the backup folder is refused
    public function test_archive_entry_outside_the_folder_is_rejected(): void
    {
        $dir = TestFiles::dir('zip-slip');
        $zip = new \ZipArchive();
        $zip->open("{$dir}/crafted.zip", \ZipArchive::CREATE);
        $zip->addFromString('../evil.sql', "DROP DATABASE x;\n");
        $zip->close();

        try {
            BackupService::extract("{$dir}/crafted.zip", $dir);
            $this->fail('A crafted archive was extracted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unexpected contents', $e->getMessage());
        }

        $this->assertFileDoesNotExist(dirname($dir) . '/evil.sql');
    }

    // An archive that holds something other than one .sql file is refused
    public function test_archive_entry_that_is_not_sql_is_rejected(): void
    {
        $dir = TestFiles::dir('zip-other');
        $zip = new \ZipArchive();
        $zip->open("{$dir}/crafted.zip", \ZipArchive::CREATE);
        $zip->addFromString('shell.php', '<?php');
        $zip->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unexpected contents');
        BackupService::extract("{$dir}/crafted.zip", $dir);
    }

    // A backup made by the job is encrypted with the configured password
    public function test_job_encrypts_the_backup_with_the_configured_password(): void
    {
        $this->assertNotSame('', (string) Config::get('app', 'backup_password', ''), 'BACKUP_PASSWORD must be set in .env.testing');
        Fixtures::submit();
        $zipName = (new CreateBackupJob())->handle();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open(BackupService::directory() . '/' . $zipName));
        $this->assertSame(\ZipArchive::EM_AES_256, $zip->statIndex(0)['encryption_method']);
        $zip->close();
    }

    // The test configuration has a backup password, so backups can be made (BackupPasswordRequiredTest covers none)
    public function test_backups_page_shows_no_notice_when_a_password_is_set(): void
    {
        $client = \Tests\Support\HttpClient::start();
        $client->loginAs('admin');
        $response = $client->get('/system/backups');

        $this->assertSame(200, $response['status']);
        $this->assertStringNotContainsString('Backups are disabled', $response['body']);
    }
}
