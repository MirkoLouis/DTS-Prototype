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
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\HttpClient;
use Tests\Support\IntegrityAudit;
use Tests\Support\LifecycleDriver;
use Tests\Support\SystemEnvironment;
use Tests\Support\SystemTestData;
use Tests\Support\SystemTestReport;
use Tests\Support\SystemTestSettings;
use Tests\Support\TamperDetection;
use Tests\Support\TamperFindings;
use Tests\Support\TamperMatrix;
use Tests\Support\TestDatabase;
use Tests\Support\TestGuard;
use Tests\Support\TestSnapshot;

/**
 * The shared-data system test: exported routes through the whole lifecycle over HTTP on one test database, then
 * verified. Opt-in (group system). Like the benchmark it does not extend Tests\TestCase, because it sets up the
 * database once for the whole run instead of before each test method.
 *
 * Phases: 0 setup and environment check, 1 lifecycle of every document, 2 baseline verification, 3 the 25 tamper
 * tactics that need no integrity key, one at a time on the shared data, and the results files.
 */
#[Group('system')]
class SystemTest extends TestCase
{
    // Documents between two progress lines
    private const PROGRESS_INTERVAL = 10;

    // Entries of a released document apart from the two of each step: submitted, accepted, ready, released
    private const ENTRIES_OUTSIDE_STEPS = 4;

    // Failure text when no completed document meets a tactic's minimum route length
    private const NO_QUALIFYING_DOCUMENT = 'Tactic %s needs a completed document with at least %d route steps, but none of the %d completed documents has so many.';

    // Events scripts/seal-chains.php writes on a database without documents, in order
    private const EXPECTED_AUDIT_EVENTS = ['database_sealed', 'chain_seals_upgraded', 'chain_seals_written'];

    // Event DocumentWorkflowService records for each refused document action
    private const REFUSED_ACTION_EVENT = 'document_action_refused';

    // The system test run: setup, lifecycle, verification
    public function test_shared_data_system_run(): void
    {
        $startedAt = hrtime(true);
        $settings = $this->settings();
        $fixtures = $this->resetDatabase();
        $fpmLimits = $this->checkEnvironment($settings);

        $documents = $this->installDocuments($settings);
        $this->sealDatabase();
        $server = HttpClient::startWithoutRateLimit($fpmLimits);
        $results = $this->runLifecycle($server, $documents);

        $baseline = $this->verifyBaseline($settings, $documents, $results, $fixtures['users']['admin']);
        $tactics = $this->runTampering($settings, $documents, $results, $fixtures['users']['admin']);

        $findings = $this->writeResults($settings, $documents, $baseline, $tactics, (hrtime(true) - $startedAt) / 1e9);
        $this->assertCount(25, $tactics);
        $this->assertSame([], $findings, "The run has findings:\n" . implode("\n", $findings));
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
     * @return array<string,int|float> the figures of the untampered run for system-test.csv; hand_offs counts the receipts
     *         recorded by scanning: one per route step plus the Records Unit's receipt back, so steps + 1 per document
     */
    private function verifyBaseline(SystemTestSettings $settings, array $documents, array $lifecycle, int $adminId): array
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
        $this->assertSame(
            array_column($lifecycle, 'tracking_code', 'id'),
            Database::getInstance()->query('SELECT id, tracking_code FROM documents ORDER BY id ASC')->fetchAll(\PDO::FETCH_KEY_PAIR),
            'The database holds only the documents of the run, each with the tracking code it was submitted with.'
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
        $this->assertAuditLogVerifies($results, $lifecycle);
        $this->assertSame([], TamperDetection::flaggedDocuments($results));

        [$signaturesChecked, $signaturesFailed] = $this->checkSignatures();
        $this->assertSame($entryCount, $signaturesChecked, 'Every log entry has its signature checked.');
        $this->assertSame(0, $signaturesFailed);

        return [
            'unique_tracking_codes' => count(array_unique($trackingCodes)),
            'hand_offs' => array_sum(array_column($lifecycle, 'steps')) + count($lifecycle),
            'signed_actions' => array_sum(array_column($lifecycle, 'signed_actions')),
            'wrong_department_refusals' => array_sum(array_column($lifecycle, 'refusals')),
            'log_entries' => $entryCount,
            'signatures_checked' => $signaturesChecked,
            'signatures_failed' => $signaturesFailed,
            'verified_percentage' => (float) $results['verified_percentage'],
        ];
    }

    /**
     * Phase 3: the tactics that need no integrity key, one at a time. The snapshot is taken once after Phase 2 and restored
     * before every tactic, so each one meets the same clean data. Progress goes to STDERR; the snapshot is discarded
     * when the phase ends, also when it throws.
     *
     * @param list<array<string,mixed>> $documents
     * @param list<array{id: int, tracking_code: string, steps: int, refusals: int, signed_actions: int}> $lifecycle
     * @return list<array<string,mixed>> one result per tactic: the columns of system-test-tamper.csv plus its findings
     */
    private function runTampering(SystemTestSettings $settings, array $documents, array $lifecycle, int $adminId): array
    {
        $completed = $this->completedDocuments($documents, $lifecycle);
        $matrix = array_values(TamperMatrix::withoutKeyHolder());
        $randomizer = new Randomizer(new Mt19937($settings->seed));
        $runId = basename(ResultWriter::dir());
        $snapshot = TestSnapshot::take();

        try {
            $tactics = [];
            foreach ($matrix as $index => [$tactic, $layer, $expectedGuard, $expectedAudit, $writeCheckpoint]) {
                $document = $this->chooseDocument($tactic, $completed, $randomizer);
                $snapshot->restore();
                $this->prepareCheckpoint($writeCheckpoint);

                $result = $this->observeTactic($tactic, $layer, $expectedGuard, $expectedAudit, $document, $adminId);
                ResultWriter::append('system-test-tamper.csv', $this->tamperCsvRow($runId, $result));
                $tactics[] = $result;

                $outcome = $result['findings'] === [] ? 'as expected' : count($result['findings']) . ' finding(s)';
                fwrite(STDERR, sprintf("System test: tactic %d of %d (%s): %s\n", $index + 1, count($matrix), $tactic, $outcome));
            }

            // Leave the shared data as Phase 2 verified it
            $snapshot->restore();
        } finally {
            $snapshot->discard();
        }

        return $tactics;
    }

    /**
     * The completed documents in id order, each with its tracking code and its installed route length.
     *
     * @return list<array{id: int, tracking_code: string, route_length: int}>
     */
    private function completedDocuments(array $documents, array $lifecycle): array
    {
        $routeLengths = [];
        foreach ($lifecycle as $index => $result) {
            $routeLengths[$result['id']] = ['tracking_code' => $result['tracking_code'], 'route_length' => count($documents[$index]['route'])];
        }

        $completed = [];
        $ids = Database::getInstance()->query("SELECT id FROM documents WHERE status = 'completed' ORDER BY id ASC")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            if (isset($routeLengths[(int) $id])) {
                $completed[] = ['id' => (int) $id] + $routeLengths[(int) $id];
            }
        }

        return $completed;
    }

    /**
     * One completed document that meets the tactic's minimum route length, drawn with the run's one randomizer.
     *
     * @param list<array{id: int, tracking_code: string, route_length: int}> $completed
     * @return array{id: int, tracking_code: string, route_length: int}
     * @throws \RuntimeException naming the tactic and the reason, before anything is applied
     */
    private function chooseDocument(string $tactic, array $completed, Randomizer $randomizer): array
    {
        $minimumSteps = TamperMatrix::minimumSteps($tactic);
        $qualifying = array_values(array_filter($completed, fn(array $document) => $document['route_length'] >= $minimumSteps));
        if ($qualifying === []) {
            throw new \RuntimeException(sprintf(self::NO_QUALIFYING_DOCUMENT, $tactic, $minimumSteps, count($completed)));
        }

        return $qualifying[$randomizer->getInt(0, count($qualifying) - 1)];
    }

    /**
     * Delete the checkpoint files the restore brought back and write a new one when the tactic is run with one.
     */
    private function prepareCheckpoint(bool $writeCheckpoint): void
    {
        foreach (glob(ChainCheckpointJob::directory() . '/checkpoint-*.json') ?: [] as $file) {
            unlink($file);
        }
        if ($writeCheckpoint) {
            (new ChainCheckpointJob())->create();
        }
    }

    /**
     * Apply one tactic, run the pre-action check and the audit, and evaluate what they showed.
     *
     * @param array{id: int, tracking_code: string, route_length: int} $document
     * @return array<string,mixed> the columns of system-test-tamper.csv plus 'findings', as raw values
     */
    private function observeTactic(string $tactic, string $layer, ?bool $expectedGuard, ?bool $expectedAudit, array $document, int $adminId): array
    {
        $database = Database::getInstance();
        $lastKeyHistoryId = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM user_public_key_histories')->fetchColumn();

        TamperMatrix::apply($tactic, $database->getConnection(), $document['id']);
        // Planted keys must be seen by every check that follows
        DigitalSignatureService::clearKeyCache();
        $expectedFlagged = TamperDetection::expectedFlagged($document['id'], $lastKeyHistoryId);

        $rowAfterTactic = $this->documentRow($document['id']);
        $entriesAfterTactic = $this->entryCount($document['id']);
        $detectedGuard = TamperDetection::preAction($document['id'], $adminId);
        $freezeEntryValid = TamperDetection::newestEntryIsSystemFreeze($document['id']);
        $rowChanged = $this->documentRow($document['id']) !== $rowAfterTactic;
        $entriesChanged = $this->entryCount($document['id']) !== $entriesAfterTactic;

        $audit = IntegrityAudit::run($adminId);
        $channels = TamperDetection::channels($audit, $document['id'], $document['tracking_code']);
        $flagged = TamperDetection::flaggedDocuments($audit);
        $detectedAudit = $channels !== [];

        $findings = TamperFindings::evaluate([
            'expected_guard' => $expectedGuard, 'detected_guard' => $detectedGuard,
            'expected_audit' => $expectedAudit, 'detected_audit' => $detectedAudit,
            'channels' => $channels, 'expected_channels' => TamperMatrix::requiredChannels($tactic), 'freeze_entry_valid' => $freezeEntryValid,
            'row_changed' => $rowChanged, 'entries_changed' => $entriesChanged,
            'flagged' => $flagged, 'expected_flagged' => $expectedFlagged,
        ]);

        return [
            'tactic' => $tactic,
            'layer' => $layer,
            'tracking_code' => $document['tracking_code'],
            'expected_guard' => $expectedGuard,
            'detected_guard' => $detectedGuard,
            'expected_audit' => $expectedAudit,
            'detected_audit' => $detectedAudit,
            'channels' => implode(',', $channels),
            'documents_flagged' => count($flagged),
            'expected_documents_flagged' => count($expectedFlagged),
            'verified_percentage' => (float) $audit['verified_percentage'],
            // The audit's own count of failing entries, not recomputed
            'failed_entries' => (int) $audit['total_mismatched_ids'],
            'as_expected' => $findings === [],
            'freeze_entry_valid' => $detectedGuard && $freezeEntryValid,
            'findings' => $findings,
        ];
    }

    /**
     * The CSV row of one tactic: expectations and detections as text, so a null expectation reads "undecided".
     *
     * @return array<string,string|int|float>
     */
    private function tamperCsvRow(string $runId, array $result): array
    {
        $text = fn(?bool $value) => match ($value) {
            true => 'detected',
            false => 'not detected',
            null => 'undecided',
        };

        return [
            'run_id' => $runId,
            'tactic' => $result['tactic'],
            'layer' => $result['layer'],
            'tracking_code' => $result['tracking_code'],
            'expected_guard' => $text($result['expected_guard']),
            'detected_guard' => $text($result['detected_guard']),
            'expected_audit' => $text($result['expected_audit']),
            'detected_audit' => $text($result['detected_audit']),
            'channels' => $result['channels'],
            'documents_flagged' => $result['documents_flagged'],
            'expected_documents_flagged' => $result['expected_documents_flagged'],
            'verified_percentage' => $result['verified_percentage'],
            'failed_entries' => $result['failed_entries'],
            'as_expected' => $result['as_expected'] ? 'yes' : 'no',
        ];
    }

    /**
     * Write system-test.csv and system-test-summary.md before the final assertions, so a run with findings leaves them.
     *
     * @param list<array<string,mixed>> $documents
     * @param array<string,int|float> $baseline
     * @param list<array<string,mixed>> $tactics
     * @return list<string> the findings of all tactics, each led by its tactic name
     */
    private function writeResults(SystemTestSettings $settings, array $documents, array $baseline, array $tactics, float $durationSeconds): array
    {
        $findings = [];
        foreach ($tactics as $tactic) {
            foreach ($tactic['findings'] as $finding) {
                $findings[] = $tactic['tactic'] . ': ' . $finding;
            }
        }

        $run = $baseline + [
            'run_id' => basename(ResultWriter::dir()),
            'documents' => $settings->documents,
            'seed' => $settings->seed,
            'tactics_run' => count($tactics),
            'tactics_as_expected' => count(array_filter($tactics, fn(array $tactic) => $tactic['as_expected'])),
            'automatic_freezes' => count(array_filter($tactics, fn(array $tactic) => $tactic['freeze_entry_valid'])),
            'findings' => $findings,
            'duration_s' => round($durationSeconds, 1),
            'run_at' => ResultWriter::now()->format('c'),
            'git_commit' => ResultWriter::gitDescribe(),
        ];

        ResultWriter::append('system-test.csv', [
            'run_id' => $run['run_id'],
            'documents' => $run['documents'],
            'seed' => $run['seed'],
            'unique_tracking_codes' => $run['unique_tracking_codes'],
            'hand_offs' => $run['hand_offs'],
            'signed_actions' => $run['signed_actions'],
            'wrong_department_refusals' => $run['wrong_department_refusals'],
            'log_entries' => $run['log_entries'],
            'signatures_checked' => $run['signatures_checked'],
            'signatures_failed' => $run['signatures_failed'],
            'verified_percentage' => $run['verified_percentage'],
            'tactics_run' => $run['tactics_run'],
            'tactics_as_expected' => $run['tactics_as_expected'],
            'automatic_freezes' => $run['automatic_freezes'],
            'findings' => count($findings),
            'duration_s' => $run['duration_s'],
            'run_at' => $run['run_at'],
            'git_commit' => $run['git_commit'],
        ]);
        file_put_contents(ResultWriter::dir() . '/system-test-summary.md', SystemTestReport::summary($run, $tactics, $documents));

        return $findings;
    }

    /**
     * The live document row.
     */
    private function documentRow(int $documentId): array
    {
        return Database::getInstance()->query('SELECT * FROM documents WHERE id = :id', [':id' => $documentId])->fetch();
    }

    /**
     * The number of log entries of one document.
     */
    private function entryCount(int $documentId): int
    {
        return (int) Database::getInstance()->query('SELECT COUNT(*) FROM document_logs WHERE document_id = :id', [':id' => $documentId])->fetchColumn();
    }

    /**
     * The system audit log verifies and holds exactly the events scripts/seal-chains.php wrote on the empty database in
     * Phase 0: the first sealing (naming the test database, with no document sealed), the upgrade record and the sealing
     * run. After them come only the wrong-department attempts of Phase 1, one refusal each on the document it was made on.
     * The audit results also say the database is sealed. Any other entry would be an event this run does not expect.
     *
     * @param list<array{id: int, tracking_code: string, steps: int, refusals: int, signed_actions: int}> $lifecycle
     */
    private function assertAuditLogVerifies(array $results, array $lifecycle): void
    {
        $auditLog = $results['audit_log'];
        $this->assertTrue($auditLog['keyed'], 'The audit log is not keyed.');
        $this->assertSame([], $auditLog['bad_lines']);
        $this->assertTrue($results['database_sealed'], 'The audit results do not record the database as sealed.');

        $entries = array_map(fn(string $line) => json_decode($line, true), array_values(array_filter(explode("\n", (string) file_get_contents(SystemAuditService::path())), 'strlen')));
        $this->assertCount((int) $auditLog['entries'], $entries);
        $setupEntries = array_slice($entries, 0, count(self::EXPECTED_AUDIT_EVENTS));
        $this->assertSame(self::EXPECTED_AUDIT_EVENTS, array_column($setupEntries, 'event'));
        $this->assertSame((string) Config::get('database', 'dbname'), $entries[0]['data']['database']);
        $this->assertSame(0, $entries[0]['data']['documents_sealed']);

        // Every later event is a refused "process" action, as many per document as the run made attempts on it
        $refused = array_slice($entries, count(self::EXPECTED_AUDIT_EVENTS));
        $this->assertSame([], array_values(array_diff(array_column($refused, 'event'), [self::REFUSED_ACTION_EVENT])), 'The audit log holds an unexpected event.');
        // array_column() skips a record without the key, so every record must have both before they are compared
        foreach ($refused as $entry) {
            $this->assertArrayHasKey('action', $entry['data'], 'A refusal names no action.');
            $this->assertArrayHasKey('document_id', $entry['data'], 'A refusal names no document.');
        }
        $this->assertCount(array_sum(array_column($lifecycle, 'refusals')), $refused, 'The number of recorded refusals differs from the attempts made.');
        $this->assertSame([], array_values(array_diff(array_column(array_column($refused, 'data'), 'action'), ['process'])), 'An action other than "process" was refused.');
        $this->assertEquals(
            array_filter(array_column($lifecycle, 'refusals', 'id')),
            array_count_values(array_column(array_column($refused, 'data'), 'document_id')),
            'Every wrong-department attempt is recorded once, on its own document.'
        );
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
