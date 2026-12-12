<?php

namespace Tests\Workflow;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use App\Modules\Integrity\Jobs\SealUnsealedJob;
use App\Modules\System\SystemAuditService;
use Tests\Support\Fixtures;
use Tests\Support\IntegrityAudit;
use Tests\TestCase;

/**
 * The seal job seals only what the newest Integrity Check sorted as sealable and what is still sealable now.
 */
class SealUnsealedJobTest extends TestCase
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
     * Two old wholly unsealed documents on a sealed database, then a check; returns the documents and the check id.
     */
    private function twoOldUnsealedAndACheck(): array
    {
        $db = Database::getInstance();
        $first = Fixtures::submit();
        $second = Fixtures::submit();
        $db->query('UPDATE document_logs SET seal = NULL');
        $db->query('UPDATE documents SET chain_seal = NULL');
        sleep(1);
        SystemAuditService::record(ChainSealService::SEALED_EVENT, ['database' => (string) Config::get('database', 'dbname')]);
        $results = IntegrityAudit::run($this->fx['users']['admin']);
        $this->assertSame(2, $results['sealing']['expected'] + $results['sealing']['expected_checkpoint']);

        return [$first, $second, $results['sealing']['check_id']];
    }

    /**
     * The chain seal of a document, or an empty string.
     */
    private function chainSeal(int $documentId): string
    {
        return (string) Database::getInstance()->query('SELECT chain_seal FROM documents WHERE id = :id', [':id' => $documentId])->fetchColumn();
    }

    /**
     * The newest audit entry of the given event.
     */
    private function lastAudit(string $event): ?array
    {
        $entries = array_map(fn ($line) => json_decode($line, true), file(SystemAuditService::path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $matches = array_values(array_filter($entries, fn ($entry) => $entry['event'] === $event));

        return $matches === [] ? null : end($matches);
    }

    /**
     * The newest notification of the given user.
     */
    private function lastNotification(int $userId): array
    {
        return Database::getInstance()->query('SELECT title, message FROM notifications WHERE user_id = :u ORDER BY id DESC LIMIT 1', [':u' => $userId])->fetch();
    }

    /**
     * Still-sealable documents are sealed; one changed since the check is skipped; the run is audited and notified.
     */
    public function test_seals_the_sealable_and_skips_a_changed_document(): void
    {
        [$first, $second, $checkId] = $this->twoOldUnsealedAndACheck();
        $adminId = $this->fx['users']['admin'];
        // Changed after the check: its row no longer matches its chain
        Database::getInstance()->query("UPDATE documents SET title = 'edited after the check' WHERE id = :id", [':id' => $second['id']]);

        (new SealUnsealedJob($checkId, $adminId))->handle();

        $this->assertNotSame('', $this->chainSeal((int) $first['id']));
        $this->assertSame('', $this->chainSeal((int) $second['id']));
        $entry = $this->lastAudit('chain_seals_written');
        $this->assertSame('system_overview', $entry['data']['source']);
        $this->assertSame($checkId, $entry['data']['check_id']);
        $this->assertSame($adminId, $entry['data']['user_id']);
        $this->assertSame(1, $entry['data']['documents_sealed']);
        $this->assertSame(1, $entry['data']['skipped']);
        $notification = $this->lastNotification($adminId);
        $this->assertSame('Sealing finished', $notification['title']);
        $this->assertStringContainsString('1 document(s) sealed, 1 skipped', $notification['message']);

        // The sealed document now passes a fresh check
        $after = IntegrityAudit::run($adminId);
        $this->assertSame(0, $after['sealing']['expected'] + $after['sealing']['expected_checkpoint']);
        $this->assertSame(1, $after['sealing']['refused']);
    }

    /**
     * A check id that is not the newest check's seals nothing.
     */
    public function test_stale_check_id_seals_nothing(): void
    {
        [$first, , $checkId] = $this->twoOldUnsealedAndACheck();
        $adminId = $this->fx['users']['admin'];

        (new SealUnsealedJob('not-' . $checkId, $adminId))->handle();

        $this->assertSame('', $this->chainSeal((int) $first['id']));
        $this->assertNull($this->lastAudit('chain_seals_written'));
        $this->assertStringContainsString('Run the Integrity Check again', $this->lastNotification($adminId)['message']);
    }

    /**
     * A document that became partly sealed since the check now sorts into review, so it is skipped.
     */
    public function test_document_now_in_review_is_skipped(): void
    {
        [$first, $second, $checkId] = $this->twoOldUnsealedAndACheck();
        // Seal the second document, then remove its chain seal: its entry seals remain, so it is partly sealed
        ChainSealService::sealExisting(false, [(int) $second['id']], true, true);
        Database::getInstance()->query('UPDATE documents SET chain_seal = NULL WHERE id = :id', [':id' => $second['id']]);

        (new SealUnsealedJob($checkId, $this->fx['users']['admin']))->handle();

        $this->assertNotSame('', $this->chainSeal((int) $first['id']));
        $this->assertSame('', $this->chainSeal((int) $second['id']));
        $this->assertSame(1, $this->lastAudit('chain_seals_written')['data']['skipped']);
    }
}
