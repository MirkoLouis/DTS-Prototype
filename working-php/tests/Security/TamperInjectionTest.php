<?php

namespace Tests\Security;

use App\Common\Database\Database;
use App\Modules\Integrity\DigitalSignatureService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Fixtures;
use Tests\Support\IntegrityAudit;
use Tests\Support\TamperDetection;
use Tests\Support\TamperMatrix;
use App\Research\ResultWriter;
use Tests\Support\ThreatActor;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tamper-injection matrix: direct-database tactics against a completed lifecycle document.
 *
 * For each tactic it records whether the pre-action integrity check (DocumentPolicy::process) blocks and freezes
 * the document, and whether a fresh IntegrityCheckJob audit flags the document, one of its log
 * entries or the checkpoint. A mismatch on a non-null expectation is a finding and fails the case;
 * null expectations are observe-only. Rows go to storage/test-results/tamper-matrix.csv.
 */
#[Group('thesis-integrity')]
class TamperInjectionTest extends TestCase
{
    private const CSV = 'tamper-matrix.csv';
    private const ROUTE = ['Cash Unit', 'Personnel Unit'];

    // One id for every row written by this PHPUnit process, so repeated runs can be told apart
    private static ?string $runId = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Remove test checkpoints from earlier cases; their heads refer to documents of a dropped database
        foreach (glob(ChainCheckpointJob::directory() . '/checkpoint-*.json') ?: [] as $file) {
            @unlink($file);
        }

        // The real audit runs in a fresh runner.php process, so start with an empty key-history cache
        DigitalSignatureService::clearKeyCache();
    }

    /**
     * tactic => [tactic, layer, expected_guard, expected_audit, write_checkpoint]
     */
    public static function tactics(): array
    {
        return TamperMatrix::tactics();
    }

    // Apply one tactic, observe both detection layers, record the row, then check non-null expectations
    #[DataProvider('tactics')]
    public function test_tactic(string $tactic, string $layer, ?bool $expectedGuard, ?bool $expectedAudit, bool $writeCheckpoint): void
    {
        // 1. A fresh, fully signed, completed lifecycle document
        $document = Fixtures::submit();
        Fixtures::advanceTo($document['id'], 'completed', self::ROUTE);

        // 2. Signed chain-head checkpoint, unless the case models deletion before any checkpoint
        if ($writeCheckpoint) {
            (new ChainCheckpointJob())->create();
        }

        // 3. The tactic, with raw PDO
        TamperMatrix::apply($tactic, Database::getInstance()->getConnection(), $document['id']);

        // 4 and 5. Pre-action integrity check first (as on the next user action), then a fresh audit
        $detectedGuard = TamperDetection::preAction($document['id'], $this->fx['users']['admin']);
        $channels = TamperDetection::channels($this->runAudit(), $document['id'], $document['tracking_code']);
        $detectedAudit = $channels !== [];

        $this->record($tactic, $layer, $expectedGuard, $detectedGuard, $expectedAudit, $detectedAudit);

        // Every mismatch on a non-null expectation is a finding
        $findings = [];
        if ($expectedGuard !== null && $expectedGuard !== $detectedGuard) {
            $findings[] = sprintf('guard expected %s, observed %s', self::text($expectedGuard), self::text($detectedGuard));
        }
        if ($expectedAudit !== null && $expectedAudit !== $detectedAudit) {
            $findings[] = sprintf('audit expected %s, observed %s (channels: %s)', self::text($expectedAudit), self::text($detectedAudit), implode(',', $channels) ?: 'none');
        }
        $this->assertSame([], $findings, "FINDING [{$tactic}]: " . implode('; ', $findings));
    }

    // Control row: unmodified chains must audit at 100% with no guard or checkpoint alarm (false-positive check)
    public function test_untouched_chains_report_100_percent(): void
    {
        // A mix of lifecycle states, all produced by the real workflow
        $documents = [];
        foreach (['completed', 'completed', 'ready_for_release', 'processing', 'in_transit', 'declined'] as $status) {
            $document = Fixtures::submit();
            Fixtures::advanceTo($document['id'], $status, self::ROUTE);
            $documents[] = $document;
        }
        $documents[] = Fixtures::submit();
        (new ChainCheckpointJob())->create();

        // The guard must let the admin act on every document and freeze none
        $guardAlarms = 0;
        foreach ($documents as $document) {
            $guardAlarms += TamperDetection::preAction($document['id'], $this->fx['users']['admin']) ? 1 : 0;
        }

        $results = $this->runAudit();
        $flagged = 0;
        foreach ($documents as $document) {
            $flagged += TamperDetection::channels($results, $document['id'], $document['tracking_code']) !== [] ? 1 : 0;
        }

        $this->record('none_untouched_control', 'none', false, $guardAlarms > 0, false, $flagged > 0);

        // Whole-system figures the System Health page shows
        $this->assertSame(0, $guardAlarms, 'Pre-action integrity check flagged an untouched document');
        $this->assertEquals(100.0, $results['verified_percentage']);
        $this->assertSame(0, $results['invalid_logs']);
        $this->assertSame(0, $results['invalid_signatures']);
        $this->assertSame(0, $results['live_state_errors_count']);

        // Every entry seal and every chain seal verifies
        $this->assertTrue($results['seal_configured']);
        $this->assertSame(0, $results['invalid_entry_seals']);
        $this->assertSame([], $results['invalid_entry_seal_ids']);
        $this->assertSame(0, $results['invalid_chain_seals']);
        $this->assertSame([], $results['invalid_chain_seal_tracking_codes']);
        $this->assertSame(0, $results['unsealed_entries']);
        $this->assertSame(0, $results['unsealed_documents']);
        $this->assertTrue($results['checkpoint']['file_intact']);
        $this->assertSame(0, $results['checkpoint']['missing_heads']);
        $this->assertSame(0, $flagged);
    }

    // Each seal tactic is caught by the named audit channel(s): the chain seal for document fields and the chain head, the entry seal for unsealed entries
    #[DataProvider('sealChannels')]
    public function test_seal_tactic_is_reported_on_the_expected_channels(string $tactic, array $expectedChannels, bool $writeCheckpoint): void
    {
        $document = Fixtures::submit();
        Fixtures::advanceTo($document['id'], 'completed', self::ROUTE);
        if ($writeCheckpoint) {
            (new ChainCheckpointJob())->create();
        }

        TamperMatrix::apply($tactic, Database::getInstance()->getConnection(), $document['id']);

        // Sort so the comparison does not depend on the order the channels are found in
        $channels = TamperDetection::channels($this->runAudit(), $document['id'], $document['tracking_code']);
        sort($channels);
        sort($expectedChannels);
        $this->assertSame($expectedChannels, $channels, "[{$tactic}] channels");
    }

    /**
     * tactic => [tactic, expected audit channels, whether a checkpoint is written first]
     */
    public static function sealChannels(): array
    {
        $rows = [
            ['edit_status_only', ['chain_seal'], false],
            ['edit_current_step', ['chain_seal'], false],
            ['edit_current_department_id', ['chain_seal'], false],
            ['edit_decline_reason', ['chain_seal'], false],
            ['edit_newest_snapshot_field', ['entry_seal'], false],
            ['null_newest_entry_seal_then_run_sealing_script', ['entry_seal'], false],
            ['delete_tail_log_without_checkpoint', ['chain_seal', 'checkpoint_head'], false],
            ['append_log_without_key_null_seal', ['entry_seal', 'chain_seal'], false],
            ['append_log_without_key_wrong_seal', ['entry_seal', 'chain_seal'], false],
            // The privileged insider with the key: nothing on the seal channels; only the off-machine checkpoint notices a deleted entry
            ['insider_with_key_edit_status_and_reseal', [], true],
            ['insider_with_key_delete_tail_log_and_reseal', ['checkpoint_head'], true],
        ];

        return array_combine(array_column($rows, 0), $rows);
    }

    // One audit requested by the admin, as the System Health page runs it
    private function runAudit(): array
    {
        return IntegrityAudit::run($this->fx['users']['admin']);
    }

    // Append one matrix row
    private function record(string $tactic, string $layer, ?bool $expectedGuard, bool $detectedGuard, ?bool $expectedAudit, bool $detectedAudit): void
    {
        ResultWriter::append(self::CSV, [
            'run_id' => self::runId(),
            'tactic' => $tactic,
            'threat_actor' => $layer === 'none' ? 'none' : ThreatActor::PRIVILEGED_INSIDER,
            'layer' => $layer,
            'expected_guard' => self::text($expectedGuard),
            'detected_guard' => self::text($detectedGuard),
            'expected_audit' => self::text($expectedAudit),
            'detected_audit' => self::text($detectedAudit),
            'run_at' => date('c'),
            'git_commit' => self::gitCommit(),
        ]);
    }

    // CSV text for a nullable boolean
    private static function text(?bool $value): string
    {
        return $value === null ? 'null' : ($value ? 'true' : 'false');
    }

    // Timestamp plus random suffix, created once per process
    private static function runId(): string
    {
        return self::$runId ??= date('Ymd\THis') . '-' . bin2hex(random_bytes(3));
    }

    // git describe of the working tree, marking uncommitted changes ('unknown' outside a repository)
    private static function gitCommit(): string
    {
        $commit = trim((string) @shell_exec('git -C ' . escapeshellarg(BASE_PATH) . ' describe --always --dirty 2>/dev/null'));

        return $commit !== '' ? $commit : 'unknown';
    }
}
