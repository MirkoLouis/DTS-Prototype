<?php

namespace Tests\Workflow;

use Tests\Support\TestDatabase;
use App\Modules\Integrity\ChainVerificationService;
use App\Modules\Documents\DocumentWorkflowService;
use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Common\Security\IntegrityKey;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use App\Modules\Integrity\Jobs\SealUnsealedJob;
use App\Modules\Integrity\ReviewList;
use App\Modules\Integrity\SealableList;
use App\Modules\Integrity\SealRecheck;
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
     * Give the key back to later tests.
     */
    protected function tearDown(): void
    {
        putenv(IntegrityKey::TEST_OVERRIDE_VARIABLE);
        parent::tearDown();
    }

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
        // Nothing recorded at all: no log file yet
        if (!is_file(SystemAuditService::path())) {
            return null;
        }
        $entries = array_map(fn ($line) => json_decode($line, true), file(SystemAuditService::path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $matches = array_values(array_filter($entries, fn ($entry) => $entry['event'] === $event));

        return $matches === [] ? null : end($matches);
    }

    /**
     * The newest notification of the given user.
     */
    private function lastNotification(int $userId): array
    {
        return Database::getInstance()->query('SELECT title, message, link FROM notifications WHERE user_id = :u ORDER BY id DESC LIMIT 1', [':u' => $userId])->fetch();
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
        $this->assertStringContainsString('1 document(s) sealed, 0 already sealed, 1 skipped', $notification['message']);
        // System Overview refreshes itself when a notification linking to it arrives
        $this->assertSame('/system-overview', $notification['link']);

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

    /**
     * The rows a document is accepted on stay locked until it is sealed, so nobody can strip a seal in between.
     */
    public function test_rows_are_locked_while_accepted_and_sealed(): void
    {
        [$first, , ] = $this->twoOldUnsealedAndACheck();
        $other = Database::openConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = [];

        $stats = ChainSealService::sealIf([(int) $first['id']], function (array $document, array $logs) use ($other, &$blocked): bool {
            foreach (['UPDATE documents SET chain_seal = NULL WHERE id = ?' => $document['id'], 'UPDATE document_logs SET seal = NULL WHERE id = ?' => $logs[0]['id']] as $sql => $id) {
                try {
                    $other->prepare($sql)->execute([$id]);
                    $blocked[] = false;
                } catch (\PDOException $e) {
                    // 1205: lock wait timeout exceeded
                    $blocked[] = str_contains($e->getMessage(), '1205');
                }
            }

            return true;
        });

        $this->assertSame([true, true], $blocked);
        $this->assertSame(1, $stats['documents_sealed']);
    }

    /**
     * Documents the callback rejects, or that no longer exist, are counted as skipped and not sealed.
     */
    public function test_seal_if_skips_rejected_and_missing_documents(): void
    {
        [$first, $second, ] = $this->twoOldUnsealedAndACheck();

        $stats = ChainSealService::sealIf([(int) $first['id'], (int) $second['id'], 999999], fn (array $document) => (int) $document['id'] === (int) $first['id']);

        $this->assertSame(1, $stats['documents_sealed']);
        $this->assertSame(2, $stats['skipped']);
        $this->assertSame('', $this->chainSeal((int) $second['id']));
    }

    /**
     * A job that fails tells the requester and still fails (so the queue lists it under Failed Jobs).
     */
    public function test_failure_is_notified_and_rethrown(): void
    {
        [, , $checkId] = $this->twoOldUnsealedAndACheck();
        $adminId = $this->fx['users']['admin'];
        putenv(IntegrityKey::TEST_OVERRIDE_VARIABLE . '=' . IntegrityKey::TEST_NO_KEY);

        try {
            (new SealUnsealedJob($checkId, $adminId))->handle();
            $this->fail('The job must fail without the key.');
        } catch (\RuntimeException $e) {
            $notification = $this->lastNotification($adminId);
            $this->assertSame('Sealing failed', $notification['title']);
            $this->assertStringContainsString('Nothing after the failed batch was sealed', $notification['message']);
            $this->assertSame('/system-overview', $notification['link']);
        }
    }

    /**
     * Review mode seals the selected review documents, skipping one that no longer verifies and ids not on the list.
     */
    public function test_review_mode_seals_selected_review_documents(): void
    {
        $db = Database::getInstance();
        $adminId = $this->fx['users']['admin'];
        $first = Fixtures::submit();
        $second = Fixtures::submit();
        $outside = Fixtures::submit();
        // Partly sealed: entry seals stripped, chain seals kept -> review
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id IN (:a, :b)', [':a' => $first['id'], ':b' => $second['id']]);
        $checkId = IntegrityAudit::run($adminId)['sealing']['check_id'];
        // Changed since the check: no longer verifies
        $db->query("UPDATE documents SET title = 'edited after the check' WHERE id = :id", [':id' => $second['id']]);

        (new SealUnsealedJob($checkId, $adminId, 'review', [(int) $first['id'], (int) $second['id'], (int) $outside['id']]))->handle();

        $sealed = fn (int $id) => (int) $db->query("SELECT COUNT(*) FROM document_logs WHERE document_id = :id AND (seal IS NULL OR seal = '')", [':id' => $id])->fetchColumn() === 0;
        $this->assertTrue($sealed((int) $first['id']));
        $this->assertFalse($sealed((int) $second['id']));
        $entry = $this->lastAudit('chain_seals_written');
        $this->assertSame('system_overview_review', $entry['data']['source']);
        $this->assertSame([(int) $first['id'], (int) $second['id']], $entry['data']['document_ids']);
        $this->assertSame(1, $entry['data']['documents_sealed']);
        $this->assertSame(1, $entry['data']['skipped']);
        $this->assertStringContainsString('1 document(s) sealed, 0 already sealed, 1 skipped (changed or no longer verifiable)', $this->lastNotification($adminId)['message']);
    }

    /**
     * Review mode with a check id that is not the newest check's seals nothing and says so.
     */
    public function test_review_mode_with_a_stale_check_seals_nothing(): void
    {
        $db = Database::getInstance();
        $adminId = $this->fx['users']['admin'];
        $document = Fixtures::submit();
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id', [':id' => $document['id']]);
        $checkId = IntegrityAudit::run($adminId)['sealing']['check_id'];

        (new SealUnsealedJob('not-' . $checkId, $adminId, SealUnsealedJob::MODE_REVIEW, [(int) $document['id']]))->handle();

        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM document_logs WHERE document_id = :id AND seal IS NOT NULL AND seal <> ''", [':id' => $document['id']])->fetchColumn());
        $this->assertNull($this->lastAudit('chain_seals_written'));
        $this->assertStringContainsString('Run the Integrity Check again', $this->lastNotification($adminId)['message']);
    }

    /**
     * Two partly sealed documents in review, a check, and both marked pending as the request does; returns them and the check id.
     */
    private function twoPendingReviewDocuments(): array
    {
        $db = Database::getInstance();
        $first = Fixtures::submit();
        $second = Fixtures::submit();
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id IN (:a, :b)', [':a' => $first['id'], ':b' => $second['id']]);
        $checkId = IntegrityAudit::run($this->fx['users']['admin'])['sealing']['check_id'];
        $this->assertTrue(ReviewList::markPending($checkId, [(int) $first['id'], (int) $second['id']]));
        $this->assertSame([], ReviewList::visible($checkId));

        return [$first, $second, $checkId];
    }

    /**
     * When the job ends, sealed documents leave the list and skipped ones come back.
     */
    public function test_review_mode_settles_the_list(): void
    {
        [$first, $second, $checkId] = $this->twoPendingReviewDocuments();
        Database::getInstance()->query("UPDATE documents SET title = 'edited after the check' WHERE id = :id", [':id' => $second['id']]);

        (new SealUnsealedJob($checkId, $this->fx['users']['admin'], SealUnsealedJob::MODE_REVIEW, [(int) $first['id'], (int) $second['id']]))->handle();

        $this->assertSame([(int) $second['id']], array_column(ReviewList::visible($checkId), 0));
        $this->assertSame([(int) $second['id']], ReviewList::allIds($checkId));
    }

    /**
     * A document sealed by an earlier job is reported as already sealed, not as changed, and leaves the list.
     */
    public function test_review_mode_reports_already_sealed_documents(): void
    {
        [$first, $second, $checkId] = $this->twoPendingReviewDocuments();
        $adminId = $this->fx['users']['admin'];
        ChainSealService::sealExisting(false, [(int) $first['id']], true, true);

        (new SealUnsealedJob($checkId, $adminId, SealUnsealedJob::MODE_REVIEW, [(int) $first['id'], (int) $second['id']]))->handle();

        $this->assertStringContainsString('1 document(s) sealed, 1 already sealed, 0 skipped', $this->lastNotification($adminId)['message']);
        $this->assertSame(1, $this->lastAudit('chain_seals_written')['data']['already_sealed']);
        $this->assertSame([], ReviewList::allIds($checkId));
    }

    /**
     * A job that fails gives its documents back to the list.
     */
    public function test_failed_review_job_returns_its_documents(): void
    {
        [$first, $second, $checkId] = $this->twoPendingReviewDocuments();
        putenv(IntegrityKey::TEST_OVERRIDE_VARIABLE . '=' . IntegrityKey::TEST_NO_KEY);

        try {
            (new SealUnsealedJob($checkId, $this->fx['users']['admin'], SealUnsealedJob::MODE_REVIEW, [(int) $first['id'], (int) $second['id']]))->handle();
            $this->fail('The job must fail without the key.');
        } catch (\RuntimeException $e) {
            $this->assertSame([(int) $first['id'], (int) $second['id']], array_column(ReviewList::visible($checkId), 0));
        }
    }

    /**
     * When a bulk job ends, sealed documents leave the sealable list, skipped ones stay, and the list can be queued again.
     */
    public function test_bulk_job_settles_the_sealable_list(): void
    {
        [$first, $second, $checkId] = $this->twoOldUnsealedAndACheck();
        Database::getInstance()->query("UPDATE documents SET title = 'edited after the check' WHERE id = :id", [':id' => $second['id']]);
        $this->assertSame(SealableList::QUEUED, SealableList::queue($checkId));
        $this->assertSame(SealableList::ALREADY_QUEUED, SealableList::queue($checkId));

        (new SealUnsealedJob($checkId, $this->fx['users']['admin']))->handle();

        $list = SealableList::current($checkId);
        $this->assertSame([(int) $second['id']], $list['document_ids']);
        $this->assertFalse($list['queued']);
    }

    /**
     * A bulk job that fails releases the list unchanged, so it can be queued again.
     */
    public function test_failed_bulk_job_releases_the_list(): void
    {
        [$first, $second, $checkId] = $this->twoOldUnsealedAndACheck();
        SealableList::queue($checkId);
        putenv(IntegrityKey::TEST_OVERRIDE_VARIABLE . '=' . IntegrityKey::TEST_NO_KEY);

        try {
            (new SealUnsealedJob($checkId, $this->fx['users']['admin']))->handle();
            $this->fail('The job must fail without the key.');
        } catch (\RuntimeException $e) {
            $list = SealableList::current($checkId);
            $this->assertEqualsCanonicalizing([(int) $first['id'], (int) $second['id']], $list['document_ids']);
            $this->assertFalse($list['queued']);
        }
    }

    /**
     * Without the integrity key seals cannot be checked: the stored failures are kept as they are, not an error.
     */
    public function test_seal_recheck_without_the_key_keeps_the_stored_list(): void
    {
        $document = Fixtures::submit();
        $logId = (int) Database::getInstance()->query('SELECT id FROM document_logs WHERE document_id = :id LIMIT 1', [':id' => $document['id']])->fetchColumn();
        putenv(IntegrityKey::TEST_OVERRIDE_VARIABLE . '=' . IntegrityKey::TEST_NO_KEY);

        $this->assertSame([$logId], SealRecheck::failingEntrySealIds([$logId]));
        $this->assertSame([$document['tracking_code']], SealRecheck::failingChainSealCodes([$document['tracking_code']]));
    }

    /**
     * A document whose status, step or release date was edited before its seals were removed is refused, not sealed.
     */
    public function test_an_edited_workflow_state_is_not_sealed(): void
    {
        $db = Database::getInstance();
        foreach (["status = 'completed'", 'current_step = 9', 'released_at = NOW()'] as $edit) {
            $document = Fixtures::submit();
            Fixtures::advanceTo($document['id'], 'processing');
            $db->query("UPDATE documents SET {$edit}, chain_seal = NULL WHERE id = :id", [':id' => $document['id']]);
            $db->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id', [':id' => $document['id']]);

            $row = $db->query('SELECT * FROM documents WHERE id = :id', [':id' => $document['id']])->fetch();
            $logs = $db->query('SELECT * FROM document_logs WHERE document_id = :id ORDER BY id', [':id' => $document['id']])->fetchAll();
            $this->assertNotNull(ChainVerificationService::verifyChain($row, $logs, true), $edit);

            $stats = ChainSealService::sealIf([$document['id']], fn () => true);
            $this->assertSame([0, 1], [$stats['documents_sealed'], count($stats['refused'])], $edit);
        }
    }

    /**
     * A frozen document matches its entries too, whoever froze it, and so does an unfrozen one.
     */
    public function test_frozen_and_unfrozen_documents_verify(): void
    {
        $service = new DocumentWorkflowService();
        $document = Fixtures::submit();
        Fixtures::advanceTo($document['id'], 'processing');
        $problem = function () use ($document): ?string {
            $db = Database::getInstance();

            return ChainVerificationService::verifyChain(
                $db->query('SELECT * FROM documents WHERE id = :id', [':id' => $document['id']])->fetch(),
                $db->query('SELECT * FROM document_logs WHERE document_id = :id ORDER BY id', [':id' => $document['id']])->fetchAll(),
                true
            );
        };

        $service->freezeDocument($document['tracking_code'], Fixtures::user('admin'), TestDatabase::PIN);
        $this->assertNull($problem());
        $service->unfreezeDocument($document['tracking_code'], Fixtures::user('admin'), TestDatabase::PIN);
        $this->assertNull($problem());
    }
}
