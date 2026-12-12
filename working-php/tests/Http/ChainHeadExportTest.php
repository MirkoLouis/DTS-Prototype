<?php

namespace Tests\Http;

use App\Modules\Integrity\ChainHeadExportService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\System\BackupService;
use App\Modules\System\SystemAuditService;
use Tests\Support\Fixtures;
use Tests\Support\HttpClient;
use Tests\Support\TestDatabase;
use Tests\TestCase;

/**
 * Export chain heads on System Overview: admin only, confirmed with the Security PIN, recorded, and served as a zip.
 */
class ChainHeadExportTest extends TestCase
{
    private const URL = '/system-health/export-chain-heads';

    /**
     * Start without an audit log and without checkpoints, so every one found afterwards came from the request.
     */
    protected function setUp(): void
    {
        parent::setUp();
        @unlink(SystemAuditService::path());
        foreach (glob(ChainCheckpointJob::directory() . '/*') ?: [] as $file) {
            unlink($file);
        }
        Fixtures::submit();
    }

    /**
     * A staff member is refused before anything is exported.
     */
    public function test_staff_cannot_export(): void
    {
        $client = HttpClient::start();
        $client->loginAs('cash.unit');
        $client->get('/');
        $response = $client->post(self::URL, ['pin' => TestDatabase::PIN]);

        $this->assertSame(403, $response['status']);
        $this->assertSame([], $this->checkpoints());
        $this->assertSame([], $this->auditEvents());
    }

    /**
     * Without a PIN the admin is sent back with a message, and nothing is exported or recorded.
     */
    public function test_export_without_a_pin_is_refused(): void
    {
        $client = $this->admin();
        $response = $client->post(self::URL, []);

        $this->assertSame(302, $response['status']);
        $this->assertSame('/system-overview', $response['headers']['location']);
        $this->assertSame([], $this->checkpoints());
        $this->assertSame([], $this->auditEvents());
        $this->assertStringContainsString('Security PIN is required.', $client->get('/system-overview')['body']);
    }

    /**
     * A wrong PIN is refused the same way.
     */
    public function test_export_with_a_wrong_pin_is_refused(): void
    {
        $client = $this->admin();
        $response = $client->post(self::URL, ['pin' => '000000']);

        $this->assertSame(302, $response['status']);
        $this->assertSame('/system-overview', $response['headers']['location']);
        $this->assertSame([], $this->checkpoints());
        $this->assertSame([], $this->auditEvents());
    }

    /**
     * With the right PIN the zip is served, one checkpoint is written, the export is recorded, and no temporary zip is left.
     */
    public function test_export_with_the_right_pin_downloads_the_zip(): void
    {
        $client = $this->admin();
        $response = $client->post(self::URL, ['pin' => TestDatabase::PIN]);

        $this->assertSame(200, $response['status']);
        $this->assertSame('application/zip', $response['headers']['content-type']);
        $this->assertMatchesRegularExpression('/^attachment; filename="chain-heads-\d{4}-\d{2}-\d{2}_\d{6}\.zip"$/', $response['headers']['content-disposition']);

        $names = $this->zipEntryNames($response['body']);
        $this->assertContains('README.txt', $names);
        $this->assertContains('system-audit.log', $names);
        $this->assertContains('system-public-key.txt', $names);
        $this->assertCount(4, $names);

        $this->assertCount(1, $this->checkpoints());
        $events = $this->auditEvents();
        $this->assertCount(1, $events);
        $this->assertSame(ChainHeadExportService::EVENT, $events[0]['event']);
        $this->assertSame($this->fx['users']['admin'], $events[0]['data']['user_id']);
        $this->assertSame([], glob(BackupService::temporaryRoot() . '/chain-heads-*.zip') ?: []);
    }

    /**
     * System Overview carries the export form, wired to the Security PIN dialog.
     */
    public function test_system_overview_shows_the_export_form(): void
    {
        $body = $this->admin()->get('/system-overview')['body'];

        $this->assertMatchesRegularExpression('/action="\/system-health\/export-chain-heads"[^>]*class="[^"]*sign-action/', $body);
    }

    /**
     * Sign in as the admin on System Overview so the CSRF token is current.
     */
    private function admin(): HttpClient
    {
        $client = HttpClient::start();
        $client->loginAs('admin');
        $client->get('/system-overview');

        return $client;
    }

    /**
     * Checkpoint files present now.
     */
    private function checkpoints(): array
    {
        return glob(ChainCheckpointJob::directory() . '/checkpoint-*.json') ?: [];
    }

    /**
     * Events in the audit log, oldest first.
     */
    private function auditEvents(): array
    {
        if (!is_file(SystemAuditService::path())) {
            return [];
        }

        return array_map(fn ($line) => json_decode($line, true), file(SystemAuditService::path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    /**
     * Entry names of a zip given as bytes.
     */
    private function zipEntryNames(string $bytes): array
    {
        $path = BackupService::temporaryRoot() . '/export-response-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'The response is not a readable zip');
        $names = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = $zip->getNameIndex($index);
        }
        $zip->close();
        unlink($path);

        return $names;
    }
}
