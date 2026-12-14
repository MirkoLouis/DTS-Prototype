<?php

namespace Tests\Http;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Modules\System\BackupService;
use App\Modules\System\Jobs\CreateBackupJob;
use App\Modules\System\SystemAuditService;
use Tests\Support\HttpClient;
use Tests\Support\TestDatabase;
use Tests\TestCase;

/**
 * Without BACKUP_PASSWORD no backup is written: the job refuses, the page disables the button, and Create and Restore
 * queue nothing. An unencrypted backup made before the rule stays in place.
 */
class BackupPasswordRequiredTest extends TestCase
{
    private const FILE = 'old-plain.sql.zip';

    // One unencrypted backup from before the rule, no audit log, and an empty backup password for this process and its server
    protected function setUp(): void
    {
        parent::setUp();
        $directory = BackupService::directory();
        foreach (glob($directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        file_put_contents("{$directory}/old-plain.sql", "SELECT 1;\n");
        BackupService::archive("{$directory}/old-plain.sql", "{$directory}/" . self::FILE);
        unlink("{$directory}/old-plain.sql");
        @unlink(SystemAuditService::path());

        putenv(BackupService::TEST_NO_PASSWORD_VARIABLE . '=1');
        // The server reads the override from its environment, so it must start after the override is set
        HttpClient::stop();
    }

    // Later tests get the configured password and a server started with it
    protected function tearDown(): void
    {
        putenv(BackupService::TEST_NO_PASSWORD_VARIABLE);
        HttpClient::stop();
        parent::tearDown();
    }

    // Sign in as the admin on the backups page so the CSRF token is current
    private function admin(): HttpClient
    {
        $client = HttpClient::start();
        $client->loginAs('admin');
        $client->get('/system/backups');
        return $client;
    }

    // The override reaches only a server these tests start, so an external one (TEST_BASE_URL) cannot be tested here
    private function requireBuiltInServer(): void
    {
        if (getenv('TEST_BASE_URL')) {
            $this->markTestSkipped('Needs the built-in server, started with ' . BackupService::TEST_NO_PASSWORD_VARIABLE . '=1.');
        }
    }

    // Jobs waiting in the queue
    private function queuedJobs(): array
    {
        return Database::getInstance()->query('SELECT payload FROM jobs ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }

    // Files in the backup folder
    private function backupFiles(): array
    {
        return array_map('basename', glob(BackupService::directory() . '/*') ?: []);
    }

    // The password is required: an empty one is refused with the setting named, the configured one is returned
    public function test_password_is_required(): void
    {
        try {
            BackupService::requirePassword();
            $this->fail('An empty BACKUP_PASSWORD was accepted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('BACKUP_PASSWORD', $e->getMessage());
        }

        putenv(BackupService::TEST_NO_PASSWORD_VARIABLE);
        $this->assertSame((string) Config::get('app', 'backup_password'), BackupService::requirePassword());
        $this->assertNotSame('', BackupService::requirePassword());
    }

    // The backup job refuses before dumping: no new file in the backup folder and no working folder left behind
    public function test_backup_job_refuses_and_writes_nothing(): void
    {
        try {
            (new CreateBackupJob())->handle();
            $this->fail('A backup was created without BACKUP_PASSWORD.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('BACKUP_PASSWORD', $e->getMessage());
        }

        $this->assertSame([self::FILE], $this->backupFiles());
        $this->assertSame([], glob(Config::testPath('temp') . '/*', GLOB_ONLYDIR) ?: []);
    }

    // Create Backup is refused with the reason: nothing queued and nothing recorded
    public function test_create_is_refused_and_queues_nothing(): void
    {
        $this->requireBuiltInServer();
        $client = $this->admin();
        $response = $client->post('/system/backups/create', []);

        $this->assertSame(302, $response['status']);
        $this->assertSame([], $this->queuedJobs());
        $this->assertFileDoesNotExist(SystemAuditService::path());
        $this->assertStringContainsString('BACKUP_PASSWORD', $client->get('/system/backups')['body']);
    }

    // Restore is refused before the PIN is checked, because its safety backup could not be encrypted
    public function test_restore_is_refused_and_queues_nothing(): void
    {
        $this->requireBuiltInServer();
        $client = $this->admin();
        $response = $client->post('/system/backups/restore/' . self::FILE, ['pin' => TestDatabase::PIN]);

        $this->assertSame(302, $response['status']);
        $this->assertSame([], $this->queuedJobs());
        $this->assertFileDoesNotExist(SystemAuditService::path());
        $this->assertSame([self::FILE], $this->backupFiles());
        $this->assertStringContainsString('BACKUP_PASSWORD', $client->get('/system/backups')['body']);
    }

    // The page explains why backups are off and disables the button
    public function test_page_disables_create_and_explains_why(): void
    {
        $this->requireBuiltInServer();
        $body = $this->admin()->get('/system/backups')['body'];

        $this->assertStringContainsString('Backups are disabled until BACKUP_PASSWORD is set', $body);
        $this->assertMatchesRegularExpression('/<button id="create-backup-button"[^>]*\sdisabled(?=[\s>])/', $body);
    }

    // With a password the button is enabled and the notice is gone
    public function test_page_enables_create_when_a_password_is_set(): void
    {
        putenv(BackupService::TEST_NO_PASSWORD_VARIABLE);
        $body = $this->admin()->get('/system/backups')['body'];

        $this->assertStringNotContainsString('Backups are disabled', $body);
        $this->assertDoesNotMatchRegularExpression('/<button id="create-backup-button"[^>]*\sdisabled(?=[\s>])/', $body);
    }
}
