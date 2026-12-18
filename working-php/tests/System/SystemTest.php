<?php

namespace Tests\System;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Modules\Integrity\DigitalSignatureService;
use App\Modules\Integrity\HashChainService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\System\SystemAuditService;
use App\Research\ResultWriter;
use App\Research\RouteReplay;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\HttpClient;
use Tests\Support\IntegrityAudit;
use Tests\Support\LifecycleDriver;
use Tests\Support\SystemEnvironment;
use Tests\Support\SystemTestData;
use Tests\Support\SystemTestSettings;
use Tests\Support\TamperDetection;
use Tests\Support\TestDatabase;
use Tests\Support\TestGuard;

/**
 * The shared-data system test: exported routes through the whole lifecycle over HTTP on one test database, then
 * verified. Opt-in (group system). Like the benchmark it does not extend Tests\TestCase, because it sets up the
 * database once for the whole run instead of before each test method.
 *
 * Phases: 0 setup and environment check, 1 lifecycle of every document, 2 baseline verification.
 */
#[Group('system')]
class SystemTest extends TestCase
{
    // Documents between two progress lines
    private const PROGRESS_INTERVAL = 10;

    // Entries of a released document apart from the two of each step: submitted, accepted, ready, released
    private const ENTRIES_OUTSIDE_STEPS = 4;

    // Events scripts/seal-chains.php writes on a database without documents, in order
    private const EXPECTED_AUDIT_EVENTS = ['database_sealed', 'chain_seals_upgraded', 'chain_seals_written'];

    // The system test run: setup, lifecycle, verification
    public function test_shared_data_system_run(): void
    {
        $settings = $this->settings();
        $fixtures = $this->resetDatabase();
        $fpmLimits = $this->checkEnvironment($settings);

        $documents = $this->installDocuments($settings);
        $this->sealDatabase();
        $server = HttpClient::startWithoutRateLimit($fpmLimits);
        $results = $this->runLifecycle($server, $documents);

        $this->verifyBaseline($settings, $documents, $results, $fixtures['users']['admin']);
    }

    /**
     * Phase 0: the settings, after refusing an external server, test-only variables and the tracking-code override.
     */
    private function settings(): SystemTestSettings
    {
        SystemEnvironment::assertNoTestHooks(getenv());
        SystemEnvironment::removeInProcessOverrides();

        return SystemTestSettings::fromEnvironment(getenv(), (string) Config::get('database', 'dbname'));
    }

    /**
     * Phase 0: what Tests\TestCase::setUp() does for every test, once: empty the response cache, delete the audit log,
     * rebuild the schema and seed the baseline.
     *
     * @return array{users: array<string,int>, departments: array<string,int>, purposes: array<string,int>}
     */
    private function resetDatabase(): array
    {
        foreach (glob(\App\Common\Middleware\CacheMiddleware::cacheDir() . '/*') ?: [] as $cached) {
            @unlink($cached);
        }
        @unlink(SystemAuditService::path());

        TestDatabase::reset();

        return TestDatabase::seedBaseline();
    }

    /**
     * Phase 0: compare the schema with the project's, read the FPM limits and write environment.json, which is
     * written before a failed comparison fails the run.
     *
     * @return array{memory_limit: string, max_execution_time: string}
     */
    private function checkEnvironment(SystemTestSettings $settings): array
    {
        $fpmLimits = SystemEnvironment::fpmLimits();
        $testDatabase = (string) Config::get('database', 'dbname');
        $comparison = SystemEnvironment::compareSchemas($testDatabase, $settings->compareDatabase);

        file_put_contents(
            ResultWriter::dir() . '/environment.json',
            json_encode(SystemEnvironment::describe($settings, $fpmLimits, $comparison), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );

        if ($comparison['status'] === 'error') {
            $this->fail("The schema comparison with {$settings->compareDatabase} failed: {$comparison['error']}");
        }
        if ($comparison['status'] !== 'equal') {
            $this->fail("The test database differs from {$settings->compareDatabase}:\n" . implode("\n", $comparison['differences']));
        }

        return $fpmLimits;
    }

    /**
     * Phase 0: draw the documents from the export and install their departments, staff, purposes and guests.
     *
     * @return list<array<string,mixed>>
     */
    private function installDocuments(SystemTestSettings $settings): array
    {
        $candidates = (new RouteReplay())->candidates(fn() => RouteReplay::readCsv($settings->exportPath));
        $drawn = SystemTestData::draw($candidates, $settings->documents, $settings->seed);
        $runLabel = preg_replace('/[^A-Za-z0-9_-]/', '-', basename(ResultWriter::dir()));

        $documents = SystemTestData::install($drawn, $runLabel);
        $this->assertCount($settings->documents, $documents, 'Every drawn document must be installed.');

        return $documents;
    }

    /**
     * Phase 0: record the test database as sealed, as the project database is, by running scripts/seal-chains.php on it
     * before the first document exists. The record lives in the system audit log (.test/logs), outside the database.
     */
    private function sealDatabase(): void
    {
        $name = (string) Config::get('database', 'dbname');
        TestGuard::assertSafe((string) Config::get('app', 'env'), $name);

        $command = [PHP_BINARY, BASE_PATH . '/scripts/seal-chains.php', '--database=' . $name];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH, array_merge(getenv(), ['APP_ENV' => 'testing']));
        if (!is_resource($process)) {
            $this->fail('Could not start scripts/seal-chains.php.');
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            $this->fail("scripts/seal-chains.php exited with {$exitCode}:\n{$output}");
        }
    }

    /**
     * Phase 1: every document, in time order, from submission to release. Progress goes to STDERR.
     *
     * @param list<array<string,mixed>> $documents
     * @return list<array{id: int, tracking_code: string, steps: int, refusals: int, signed_actions: int}>
     */
    private function runLifecycle(HttpClient $server, array $documents): array
    {
        $driver = new LifecycleDriver($server, SystemTestData::staffByDepartment());
        $total = count($documents);
        $results = [];
        foreach ($documents as $index => $document) {
            $results[] = $driver->run($document);
            $done = $index + 1;
            if ($done % self::PROGRESS_INTERVAL === 0 || $done === $total) {
                fwrite(STDERR, "System test: {$done} of {$total} documents released\n");
            }
        }

        return $results;
    }

    /**
     * Phase 2: the integrity audit, the signatures, the audit log and the tracking codes, against counts that come
     * from the installed documents.
     *
     * @param list<array<string,mixed>> $documents
     * @param list<array{id: int, tracking_code: string, steps: int, refusals: int, signed_actions: int}> $lifecycle
     */
    private function verifyBaseline(SystemTestSettings $settings, array $documents, array $lifecycle, int $adminId): void
    {
        $expectedEntries = array_sum(array_map(fn(array $document) => 2 * count($document['route']) + self::ENTRIES_OUTSIDE_STEPS, $documents));
        $this->assertGreaterThan(0, $expectedEntries, 'A run without documents cannot pass.');

        $trackingCodes = array_column($lifecycle, 'tracking_code');
        $this->assertCount($settings->documents, $lifecycle, 'Every document ran through to its release.');
        $this->assertCount($settings->documents, array_unique($trackingCodes));
        $this->assertSame(
            array_map(fn(array $document) => count($document['route']), $documents),
            array_column($lifecycle, 'steps'),
            'Every document went through as many steps as its installed route has.'
        );

        $this->assertSame(
            $settings->documents,
            $this->countRows("SELECT COUNT(*) FROM documents WHERE status = 'completed'"),
            'Every document is released.'
        );
        $entryCount = $this->countRows('SELECT COUNT(*) FROM document_logs');
        $this->assertSame($expectedEntries, $entryCount);

        (new ChainCheckpointJob())->create();
        $results = IntegrityAudit::run($adminId);

        $this->assertEquals(100.0, $results['verified_percentage']);
        $this->assertSame($entryCount, (int) $results['total_logs']);
        foreach (['invalid_logs', 'invalid_signatures', 'live_state_errors_count', 'invalid_entry_seals', 'invalid_chain_seals', 'unsealed_entries', 'unsealed_documents'] as $key) {
            $this->assertSame(0, (int) $results[$key], $key);
        }
        $this->assertNotNull($results['checkpoint'], 'The checkpoint written before the audit was not read.');
        $this->assertSame(0, (int) $results['checkpoint']['missing_heads'], 'checkpoint missing_heads');
        $this->assertTrue($results['checkpoint']['file_intact']);
        $this->assertAuditLogVerifies($results);
        $this->assertSame([], TamperDetection::flaggedDocuments($results));

        [$signaturesChecked, $signaturesFailed] = $this->checkSignatures();
        $this->assertSame($entryCount, $signaturesChecked, 'Every log entry has its signature checked.');
        $this->assertSame(0, $signaturesFailed);
    }

    /**
     * The system audit log verifies and holds exactly the events scripts/seal-chains.php wrote on the empty database in
     * Phase 0: the first sealing (naming the test database, with no document sealed), the upgrade record and the sealing
     * run. The audit results also say the database is sealed. A later entry would be an event this run does not expect.
     */
    private function assertAuditLogVerifies(array $results): void
    {
        $auditLog = $results['audit_log'];
        $this->assertTrue($auditLog['keyed'], 'The audit log is not keyed.');
        $this->assertSame([], $auditLog['bad_lines']);
        $this->assertTrue($results['database_sealed'], 'The audit results do not record the database as sealed.');

        $entries = array_map(fn(string $line) => json_decode($line, true), array_values(array_filter(explode("\n", (string) file_get_contents(SystemAuditService::path())), 'strlen')));
        $this->assertSame(self::EXPECTED_AUDIT_EVENTS, array_column($entries, 'event'));
        $this->assertCount((int) $auditLog['entries'], $entries);
        $this->assertSame((string) Config::get('database', 'dbname'), $entries[0]['data']['database']);
        $this->assertSame(0, $entries[0]['data']['documents_sealed']);
    }

    /**
     * Verify every entry's signature with the signed message ChainVerificationService::checkEntry() builds, against
     * the key the signer held at the time.
     *
     * @return array{0: int, 1: int} entries checked, entries that failed
     */
    private function checkSignatures(): array
    {
        $checked = 0;
        $failed = 0;
        $expectedPreviousHash = HashChainService::GENESIS_HASH;
        $currentDocumentId = null;
        $logs = Database::getInstance()->query('SELECT * FROM document_logs ORDER BY document_id ASC, id ASC');
        foreach ($logs as $log) {
            if ($log['document_id'] !== $currentDocumentId) {
                $currentDocumentId = $log['document_id'];
                $expectedPreviousHash = HashChainService::GENESIS_HASH;
            }
            $checked++;
            $message = HashChainService::signedMessage(
                (int) $log['document_id'],
                $log['action'],
                HashChainService::logTimestamp($log['created_at']),
                $expectedPreviousHash,
                (string) $log['document_state_hash'],
                (string) ($log['remarks'] ?? '')
            );
            $userId = $log['user_id'] !== null ? (int) $log['user_id'] : null;
            if (!DigitalSignatureService::verifySignature($userId, $log['created_at'], $message, $log['signature'])['valid']) {
                $failed++;
            }
            $expectedPreviousHash = $log['hash'];
        }

        return [$checked, $failed];
    }

    /**
     * The single number a count query returns.
     */
    private function countRows(string $sql): int
    {
        return (int) Database::getInstance()->query($sql)->fetchColumn();
    }
}
