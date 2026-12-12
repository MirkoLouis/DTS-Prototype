<?php

namespace Tests\Workflow;

use App\Common\Config\Config;
use App\Modules\Integrity\ChainHeadExportService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\System\BackupService;
use App\Modules\System\SystemAuditService;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * The chain-head export zip holds a fresh signed checkpoint that verifies on another machine with only the
 * public key, plus the system audit log (which records the export itself) and a README.
 */
class ChainHeadExportServiceTest extends TestCase
{
    private const ENTRIES = ['README.txt', 'system-audit.log', 'system-public-key.txt'];

    /** @var string[] zips created by a test, removed afterwards */
    private array $zips = [];

    /**
     * Start without an audit log, so the export must create it.
     */
    protected function setUp(): void
    {
        parent::setUp();
        @unlink(SystemAuditService::path());
    }

    /**
     * Remove the zips the test created.
     */
    protected function tearDown(): void
    {
        foreach ($this->zips as $zip) {
            @unlink($zip);
        }
        parent::tearDown();
    }

    /**
     * The checkpoint in the zip is the file just written, and its root and signature verify offline.
     */
    public function test_export_contains_a_verifiable_checkpoint(): void
    {
        Fixtures::submit();
        Fixtures::submit();

        $entries = $this->exportEntries();

        $checkpointNames = array_values(array_filter(array_keys($entries), fn ($name) => str_starts_with($name, 'checkpoint-')));
        $this->assertCount(1, $checkpointNames);
        $this->assertMatchesRegularExpression('/^checkpoint-\d{4}-\d{2}-\d{2}_\d{6}\.json$/', $checkpointNames[0]);
        $others = array_keys($entries);
        sort($others);
        $this->assertSame(self::ENTRIES, array_values(array_diff($others, $checkpointNames)));

        $checkpoint = json_decode($entries[$checkpointNames[0]], true);
        $this->assertSame(2, $checkpoint['document_count']);
        $this->assertCheckpointVerifies($checkpoint, $entries['system-public-key.txt']);
        $this->assertSame((string) file_get_contents(ChainCheckpointJob::directory() . '/' . $checkpointNames[0]), $entries[$checkpointNames[0]]);
    }

    /**
     * The export is recorded before the zip is built, so the exported audit log contains its own record.
     */
    public function test_export_is_recorded_and_the_zip_contains_its_own_record(): void
    {
        Fixtures::submit();
        $adminId = $this->fx['users']['admin'];

        $entries = $this->exportEntries($adminId);

        $lines = file(SystemAuditService::path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $last = json_decode(end($lines), true);
        $this->assertSame(ChainHeadExportService::EVENT, $last['event']);
        $data = $last['data'];
        ksort($data);
        $this->assertSame(['checkpoint', 'document_count', 'root', 'user_id'], array_keys($data));
        $this->assertSame($adminId, $data['user_id']);
        $this->assertSame(1, $data['document_count']);
        $this->assertStringContainsString('"' . ChainHeadExportService::EVENT . '"', $entries['system-audit.log']);
        $this->assertSame([], SystemAuditService::verify()['bad_lines']);
    }

    /**
     * The README explains how to check the root and the signature without the app.
     */
    public function test_readme_explains_the_offline_check(): void
    {
        $readme = $this->exportEntries()['README.txt'];

        $this->assertStringContainsString('checkpoint|', $readme);
        $this->assertStringContainsString('system-public-key.txt', $readme);
        $this->assertStringContainsString('sha256', $readme);
    }

    /**
     * The README's own PHP snippet, run in a folder holding the extracted files, prints "root OK" and "signature OK".
     */
    public function test_readme_snippet_verifies_the_exported_checkpoint(): void
    {
        Fixtures::submit();
        $entries = $this->exportEntries();
        $folder = BackupService::temporaryRoot() . '/chain-heads-readme-' . bin2hex(random_bytes(4));
        mkdir($folder);
        foreach ($entries as $name => $bytes) {
            file_put_contents("{$folder}/{$name}", $bytes);
        }

        $this->assertSame(1, preg_match("/php -r '\n(.*?)\n'/s", $entries['README.txt'], $match), 'The README has no php -r snippet');
        $process = proc_open([PHP_BINARY, '-r', $match[1]], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $folder);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        array_map('unlink', glob("{$folder}/*"));
        rmdir($folder);

        $this->assertSame(0, $exit, $stderr);
        $this->assertSame("root OK\nsignature OK\n", $stdout, $stderr);
    }

    /**
     * When the zip cannot be written the export throws, leaves no temporary file, and the request stays on record.
     */
    public function test_failed_zip_throws_and_leaves_no_file(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores directory permissions, so the write cannot be made to fail');
        }
        Fixtures::submit();
        $directory = BackupService::temporaryRoot();
        $before = glob($directory . '/chain-heads-*.zip') ?: [];
        chmod($directory, 0555);
        try {
            ChainHeadExportService::export($this->fx['users']['admin']);
            $this->fail('The export did not throw although the zip could not be written');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The chain-head export could not be written.', $exception->getMessage());
        } finally {
            chmod($directory, 0777);
        }

        $this->assertSame($before, glob($directory . '/chain-heads-*.zip') ?: []);
        $lines = file(SystemAuditService::path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertSame(ChainHeadExportService::EVENT, json_decode(end($lines), true)['event']);
    }

    /**
     * A database without documents still exports a checkpoint that verifies.
     */
    public function test_empty_database_exports_and_verifies(): void
    {
        $entries = $this->exportEntries();

        $checkpoint = json_decode($this->checkpointEntry($entries), true);
        $this->assertSame(0, $checkpoint['document_count']);
        $this->assertCheckpointVerifies($checkpoint, $entries['system-public-key.txt']);
    }

    /**
     * Two exports in a row (possibly within the same second) both carry a checkpoint that verifies.
     */
    public function test_two_exports_in_a_row_both_verify(): void
    {
        Fixtures::submit();

        foreach ([$this->exportEntries(), $this->exportEntries()] as $entries) {
            $this->assertCheckpointVerifies(json_decode($this->checkpointEntry($entries), true), $entries['system-public-key.txt']);
        }
    }

    /**
     * Run the export and return the zip's entries as name => bytes.
     */
    private function exportEntries(?int $userId = null): array
    {
        $result = ChainHeadExportService::export($userId ?? $this->fx['users']['admin']);
        $this->zips[] = $result['path'];
        $this->assertMatchesRegularExpression('/^chain-heads-\d{4}-\d{2}-\d{2}_\d{6}\.zip$/', $result['download_name']);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($result['path']) === true, 'The export is not a readable zip');
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $entries[$name] = (string) $zip->getFromIndex($index);
        }
        $zip->close();

        return $entries;
    }

    /**
     * The bytes of the single checkpoint entry.
     */
    private function checkpointEntry(array $entries): string
    {
        foreach ($entries as $name => $bytes) {
            if (str_starts_with($name, 'checkpoint-')) {
                return $bytes;
            }
        }
        $this->fail('The export has no checkpoint entry');
    }

    /**
     * Recompute the root and check the Ed25519 signature exactly as the README tells an outside reader to.
     */
    private function assertCheckpointVerifies(array $checkpoint, string $publicKeyEntry): void
    {
        $root = hash('sha256', json_encode($checkpoint['heads'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->assertSame($checkpoint['root'], $root);

        $publicKey = base64_decode(trim($publicKeyEntry), true);
        $this->assertSame(Config::get('app', 'system_signing_public'), trim($publicKeyEntry));
        $this->assertTrue(sodium_crypto_sign_verify_detached(
            base64_decode($checkpoint['signature'], true),
            "checkpoint|{$checkpoint['created_at']}|{$checkpoint['root']}",
            $publicKey
        ));
    }
}
