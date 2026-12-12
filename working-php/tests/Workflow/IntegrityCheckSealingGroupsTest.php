<?php

namespace Tests\Workflow;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Common\Security\IntegrityKey;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use App\Modules\System\SystemAuditService;
use Tests\Support\Fixtures;
use Tests\Support\IntegrityAudit;
use Tests\TestCase;

/**
 * The Integrity Check sorts documents with missing seals into groups and lists the bulk-sealable ones in a side file.
 */
class IntegrityCheckSealingGroupsTest extends TestCase
{
    /**
     * Start without an audit log, checkpoints or a sealable list.
     */
    protected function setUp(): void
    {
        parent::setUp();
        @unlink(SystemAuditService::path());
        @unlink(IntegrityCheckJob::sealablePath());
        @unlink(IntegrityCheckJob::reviewPath());
        foreach (glob(ChainCheckpointJob::directory() . '/*') ?: [] as $file) {
            unlink($file);
        }
    }

    /**
     * Give the key back to later tests.
     */
    protected function tearDown(): void
    {
        putenv(IntegrityKey::TEST_OVERRIDE_VARIABLE);
        parent::tearDown();
    }

    /**
     * Old wholly unsealed data is sealable; a partly stripped chain is review; an edited unsealed one is refused.
     */
    public function test_groups_and_sealable_list(): void
    {
        $db = Database::getInstance();

        // B (old, wholly unsealed) and D (old, wholly unsealed, row edited afterwards), both written before the sealing
        $old = Fixtures::submit();
        $edited = Fixtures::submit();
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id IN (:a, :b)', [':a' => $old['id'], ':b' => $edited['id']]);
        $db->query('UPDATE documents SET chain_seal = NULL WHERE id IN (:a, :b)', [':a' => $old['id'], ':b' => $edited['id']]);
        $db->query("UPDATE documents SET title = 'changed outside the app' WHERE id = :id", [':id' => $edited['id']]);

        // The sealing is recorded strictly after B's and D's entries
        sleep(1);
        SystemAuditService::record(ChainSealService::SEALED_EVENT, ['database' => (string) Config::get('database', 'dbname')]);

        // A: sealed normally; C: its entry seals stripped, chain seal kept
        Fixtures::submit();
        $stripped = Fixtures::submit();
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id', [':id' => $stripped['id']]);

        $results = IntegrityAudit::run($this->fx['users']['admin']);

        $sealing = $results['sealing'];
        $this->assertSame(1, $sealing['expected'] + $sealing['expected_checkpoint']);
        $this->assertSame(1, $sealing['review']);
        $this->assertSame(1, $sealing['refused']);
        $this->assertSame([$stripped['tracking_code']], $sealing['review_tracking_codes']);
        // The full review list (no cap), with ids and reasons, for the review modal
        $review = json_decode((string) file_get_contents(IntegrityCheckJob::reviewPath()), true);
        $this->assertSame($sealing['check_id'], $review['check_id']);
        $this->assertSame([[(int) $stripped['id'], $stripped['tracking_code'], 'partly sealed: a seal may have been removed']], $review['documents']);
        $this->assertSame($edited['tracking_code'], $sealing['refused_documents'][0][0]);
        $this->assertNotNull($sealing['cutoff']);

        $sealable = json_decode((string) file_get_contents(IntegrityCheckJob::sealablePath()), true);
        $this->assertSame($sealing['check_id'], $sealable['check_id']);
        $this->assertSame([(int) $old['id']], $sealable['document_ids']);

        // The existing counters keep their meaning: on a sealed database missing seals are invalid, not "unsealed"
        $this->assertSame(0, $results['unsealed_documents']);
        $this->assertGreaterThan(0, $results['invalid_entry_seals']);
    }

    /**
     * Without the integrity key nothing is sorted and nothing is offered for sealing.
     */
    public function test_no_key_means_no_sealing_groups(): void
    {
        $document = Fixtures::submit();
        Database::getInstance()->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id', [':id' => $document['id']]);
        putenv(IntegrityKey::TEST_OVERRIDE_VARIABLE . '=' . IntegrityKey::TEST_NO_KEY);

        $results = IntegrityAudit::run($this->fx['users']['admin']);

        $this->assertNull($results['sealing']);
        $this->assertFalse(is_file(IntegrityCheckJob::sealablePath()) && json_decode((string) file_get_contents(IntegrityCheckJob::sealablePath()), true)['document_ids'] !== []);
    }

    /**
     * An audit log that no longer verifies cannot vouch for the cutoff: every candidate goes to review, nothing is sealable.
     */
    public function test_altered_audit_log_sends_everything_to_review(): void
    {
        $db = Database::getInstance();
        $old = Fixtures::submit();
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id', [':id' => $old['id']]);
        $db->query('UPDATE documents SET chain_seal = NULL WHERE id = :id', [':id' => $old['id']]);
        sleep(1);
        SystemAuditService::record(ChainSealService::SEALED_EVENT, ['database' => (string) Config::get('database', 'dbname')]);
        SystemAuditService::record('unrelated_event', ['note' => 'original']);
        // Change one byte of the last line's data without fixing its mac
        $lines = file(SystemAuditService::path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $lines[count($lines) - 1] = str_replace('original', 'origina1', $lines[count($lines) - 1]);
        file_put_contents(SystemAuditService::path(), implode("\n", $lines) . "\n");

        $results = IntegrityAudit::run($this->fx['users']['admin']);

        $this->assertNotSame([], $results['audit_log']['bad_lines']);
        $this->assertSame(0, $results['sealing']['expected'] + $results['sealing']['expected_checkpoint']);
        $this->assertSame(1, $results['sealing']['review']);
        $this->assertSame([$old['tracking_code']], $results['sealing']['review_tracking_codes']);
        $this->assertSame([], json_decode((string) file_get_contents(IntegrityCheckJob::sealablePath()), true)['document_ids']);
    }

    /**
     * On a database never recorded as sealed there is no cutoff: a wholly unsealed chain that verifies is sealable,
     * however recent its entries.
     */
    public function test_database_never_sealed_makes_unsealed_documents_sealable(): void
    {
        $db = Database::getInstance();
        $document = Fixtures::submit();
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id', [':id' => $document['id']]);
        $db->query('UPDATE documents SET chain_seal = NULL WHERE id = :id', [':id' => $document['id']]);

        $results = IntegrityAudit::run($this->fx['users']['admin']);

        $this->assertFalse($results['database_sealed']);
        $this->assertNull($results['sealing']['cutoff']);
        $this->assertSame(1, $results['sealing']['expected']);
        $this->assertSame(0, $results['sealing']['review']);
        $this->assertSame([(int) $document['id']], json_decode((string) file_get_contents(IntegrityCheckJob::sealablePath()), true)['document_ids']);
        // The existing counters still call it unsealed, not tampered
        $this->assertSame(1, $results['unsealed_documents']);
        $this->assertSame(0, $results['invalid_chain_seals']);
    }
}
