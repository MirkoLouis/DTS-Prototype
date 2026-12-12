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
}
