<?php

namespace Tests\Workflow;

use Tests\Support\IntegrityAudit;
use App\Modules\System\SystemAuditService;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use App\Modules\Integrity\IntegrityCheckService;
use App\Modules\Integrity\AccountSealService;
use App\Modules\Integrity\ChainSealService;
use App\Common\Database\Database;
use App\Modules\Integrity\HashChainService;
use App\Modules\Integrity\PreActionIntegrityService;
use App\Modules\Documents\Jobs\CleanupStalePendingDocumentsJob;
use App\Modules\Users\UserModel;
use App\Modules\Documents\DocumentWorkflowService;
use Tests\Support\Fixtures;
use Tests\Support\TestDatabase;
use Tests\TestCase;

class UnfreezeStatusTest extends TestCase
{
    // Fetch the document row by id
    private function doc(int $id): array
    {
        return Database::getInstance()->query('SELECT * FROM documents WHERE id = :id', [':id' => $id])->fetch();
    }

    // Load the admin user
    private function admin(): UserModel
    {
        return UserModel::findById($this->fx['users']['admin']);
    }

    // Count the log rows of a document
    private function logCount(int $id): int
    {
        return (int) Database::getInstance()->query('SELECT COUNT(*) c FROM document_logs WHERE document_id = :id', [':id' => $id])->fetch()['c'];
    }

    // Freeze then unfreeze once, returning the restored status
    private function cycle(string $code): string
    {
        $service = new DocumentWorkflowService();
        $service->freezeDocument($code, $this->admin(), TestDatabase::PIN);
        return $service->unfreezeDocument($code, $this->admin(), TestDatabase::PIN);
    }

    // A declined document must come back as declined
    public function test_unfreeze_declined_document_restores_declined(): void
    {
        $s = Fixtures::submit();
        Fixtures::advanceTo($s['id'], 'declined');

        $this->assertSame('declined', $this->cycle($s['tracking_code']));
        $this->assertSame('declined', $this->doc($s['id'])['status']);
    }

    // A second freeze/unfreeze cycle must not degrade the status
    public function test_unfreeze_after_second_freeze_restores_original_status(): void
    {
        $s = Fixtures::submit();
        Fixtures::advanceTo($s['id'], 'completed');

        $this->assertSame('completed', $this->cycle($s['tracking_code']));
        $this->assertSame('completed', $this->cycle($s['tracking_code']));
        $this->assertSame('completed', $this->doc($s['id'])['status']);
    }

    // Auto-resolve of a declined document restores status and tampered title
    public function test_autoresolve_declined_document_restores_declined(): void
    {
        $s = Fixtures::submit(['title' => 'Original Title']);
        Fixtures::advanceTo($s['id'], 'declined');
        Database::getInstance()->query('UPDATE documents SET title = :t WHERE id = :id', [':t' => 'Tampered', ':id' => $s['id']]);

        $status = (new DocumentWorkflowService())->autoResolveDocument($s['tracking_code'], $this->admin(), TestDatabase::PIN);

        $this->assertSame('declined', $status);
        $this->assertSame('Original Title', $this->doc($s['id'])['title']);
    }

    // A pending document must come back as pending
    public function test_unfreeze_pending_restores_pending(): void
    {
        $s = Fixtures::submit();

        $this->assertSame('pending', $this->cycle($s['tracking_code']));
        $this->assertSame('pending', $this->doc($s['id'])['status']);
    }

    // A document declined by the timeout job must come back as declined
    public function test_unfreeze_timeout_declined_document_restores_declined(): void
    {
        $s = Fixtures::submit();
        (new CleanupStalePendingDocumentsJob())->handle(0);
        $this->assertSame('declined', $this->doc($s['id'])['status']);

        $this->assertSame('declined', $this->cycle($s['tracking_code']));
        $this->assertSame('declined', $this->doc($s['id'])['status']);
    }

    // A snapshot that does not match its recorded hash must not be restored
    public function test_autoresolve_refuses_tampered_snapshot(): void
    {
        $db = Database::getInstance();
        $s = Fixtures::submit(['title' => 'Original Title']);
        Fixtures::advanceTo($s['id'], 'completed');

        // Tamper the live row and the newest restorable log's snapshot
        $db->query('UPDATE documents SET title = :t WHERE id = :id', [':t' => 'Tampered', ':id' => $s['id']]);
        $log = $db->query("SELECT id, document_snapshot FROM document_logs WHERE document_id = :id AND action NOT LIKE 'ADMIN:%' AND action <> 'System Auto-Freeze' AND document_snapshot IS NOT NULL ORDER BY id DESC LIMIT 1", [':id' => $s['id']])->fetch();
        $snap = json_decode($log['document_snapshot'], true);
        $snap['title'] = 'ATTACKER';
        $db->query('UPDATE document_logs SET document_snapshot = :s WHERE id = :id', [':s' => json_encode($snap), ':id' => $log['id']]);

        $before = $this->doc($s['id']);
        $logsBefore = $this->logCount($s['id']);

        // Expect refusal with nothing written
        try {
            (new DocumentWorkflowService())->autoResolveDocument($s['tracking_code'], $this->admin(), TestDatabase::PIN);
            $this->fail('Auto-resolve should have refused the tampered snapshot.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('cannot be trusted for recovery', $e->getMessage());
        }
        $this->assertEquals($before, $this->doc($s['id']));
        $this->assertSame('Tampered', $this->doc($s['id'])['title']);
        $this->assertSame($logsBefore, $this->logCount($s['id']));
    }

    // A genuine snapshot restores the document and the chain still verifies
    public function test_autoresolve_restores_from_verified_snapshot(): void
    {
        $s = Fixtures::submit(['title' => 'Original Title']);
        Fixtures::advanceTo($s['id'], 'completed');
        Database::getInstance()->query('UPDATE documents SET title = :t WHERE id = :id', [':t' => 'Tampered', ':id' => $s['id']]);

        $status = (new DocumentWorkflowService())->autoResolveDocument($s['tracking_code'], $this->admin(), TestDatabase::PIN);

        $this->assertSame('completed', $status);
        $this->assertSame('Original Title', $this->doc($s['id'])['title']);
        $this->assertTrue(PreActionIntegrityService::passes($this->doc($s['id'])));
    }

    // Fetch the newest restorable log row (same filter as the service)
    private function restorableLog(int $id): array
    {
        return Database::getInstance()->query("SELECT * FROM document_logs WHERE document_id = :id AND action NOT LIKE 'ADMIN:%' AND action <> 'System Auto-Freeze' AND document_snapshot IS NOT NULL ORDER BY id DESC LIMIT 1", [':id' => $id])->fetch();
    }

    // Run auto-resolve and assert it refuses without writing anything
    private function assertAutoResolveRefused(int $id, string $code): void
    {
        $before = $this->doc($id);
        $logsBefore = $this->logCount($id);

        // Expect the untrusted-snapshot refusal
        try {
            (new DocumentWorkflowService())->autoResolveDocument($code, $this->admin(), TestDatabase::PIN);
            $this->fail('Auto-resolve should have refused the untrusted snapshot.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->assertStringContainsString('cannot be trusted for recovery', $e->getMessage());
            $this->assertStringContainsString('restoring a backup', $e->getMessage());
        }

        // The specific reason is in the system audit log: the snapshot was edited, which the entry seal (it covers the snapshot) catches first
        $lines = file(\App\Modules\System\SystemAuditService::path(), FILE_IGNORE_NEW_LINES);
        $record = json_decode((string) end($lines), true);
        $this->assertSame('recovery_refused', $record['event']);
        $this->assertSame($code, $record['data']['tracking_code']);
        $this->assertStringContainsString('has an invalid seal', $record['data']['reason']);

        // Nothing may have been written
        $this->assertEquals($before, $this->doc($id));
        $this->assertSame($logsBefore, $this->logCount($id));
    }

    // Editing the snapshot and its state hash consistently must still be refused (chain hash and signature break)
    public function test_autoresolve_refuses_snapshot_with_forged_state_hash(): void
    {
        $db = Database::getInstance();
        $s = Fixtures::submit(['title' => 'Original Title']);
        Fixtures::advanceTo($s['id'], 'completed');

        // Tamper the live row, then forge both snapshot and state hash on the restorable log
        $db->query('UPDATE documents SET title = :t WHERE id = :id', [':t' => 'Tampered', ':id' => $s['id']]);
        $log = $this->restorableLog($s['id']);
        $snap = json_decode($log['document_snapshot'], true);
        $snap['title'] = 'ATTACKER';
        $db->query('UPDATE document_logs SET document_snapshot = :s, document_state_hash = :h WHERE id = :id', [
            ':s' => json_encode($snap),
            ':h' => HashChainService::calculateStateHash($snap),
            ':id' => $log['id']
        ]);

        $this->assertAutoResolveRefused($s['id'], $s['tracking_code']);
        $this->assertSame('Tampered', $this->doc($s['id'])['title']);
    }

    // A snapshot and hash copied from another document must be refused
    public function test_autoresolve_refuses_snapshot_copied_from_another_document(): void
    {
        $db = Database::getInstance();
        $victim = Fixtures::submit(['title' => 'Victim Title']);
        Fixtures::advanceTo($victim['id'], 'completed');
        $donor = Fixtures::submit(['title' => 'Donor Title']);
        Fixtures::advanceTo($donor['id'], 'completed');

        // Tamper the victim row, then copy the donor's snapshot and state hash onto the victim's restorable log
        $db->query('UPDATE documents SET title = :t WHERE id = :id', [':t' => 'Tampered', ':id' => $victim['id']]);
        $donorLog = $this->restorableLog($donor['id']);
        $victimLog = $this->restorableLog($victim['id']);
        $db->query('UPDATE document_logs SET document_snapshot = :s, document_state_hash = :h WHERE id = :id', [
            ':s' => $donorLog['document_snapshot'],
            ':h' => $donorLog['document_state_hash'],
            ':id' => $victimLog['id']
        ]);

        $this->assertAutoResolveRefused($victim['id'], $victim['tracking_code']);
        $this->assertSame('Tampered', $this->doc($victim['id'])['title']);
    }

    // Move the release date of a released document with SQL and return the real one
    private function forgeReleaseDate(int $id): string
    {
        $real = $this->doc($id)['released_at'];
        Database::getInstance()->query("UPDATE documents SET released_at = released_at - INTERVAL 10 DAY WHERE id = :id", [':id' => $id]);
        $this->assertNotSame($real, $this->doc($id)['released_at']);

        return $real;
    }

    // Auto-resolve puts the signed release date back instead of sealing a forged one
    public function test_autoresolve_restores_the_release_date(): void
    {
        $s = Fixtures::submit();
        Fixtures::advanceTo($s['id'], 'completed');
        $real = $this->forgeReleaseDate($s['id']);

        (new DocumentWorkflowService())->autoResolveDocument($s['tracking_code'], $this->admin(), TestDatabase::PIN);

        $this->assertSame($real, $this->doc($s['id'])['released_at']);
        $this->assertTrue(PreActionIntegrityService::passes($this->doc($s['id'])));
    }

    // So does freezing and unfreezing
    public function test_unfreeze_restores_the_release_date(): void
    {
        $s = Fixtures::submit();
        Fixtures::advanceTo($s['id'], 'completed');
        $real = $this->forgeReleaseDate($s['id']);

        $this->cycle($s['tracking_code']);

        $this->assertSame($real, $this->doc($s['id'])['released_at']);
    }

    // A release date written into a document that was never released is removed
    public function test_autoresolve_removes_a_release_date_that_never_happened(): void
    {
        $s = Fixtures::submit();
        Fixtures::advanceTo($s['id'], 'processing');
        Database::getInstance()->query('UPDATE documents SET released_at = NOW() WHERE id = :id', [':id' => $s['id']]);

        (new DocumentWorkflowService())->autoResolveDocument($s['tracking_code'], $this->admin(), TestDatabase::PIN);

        $this->assertNull($this->doc($s['id'])['released_at']);
    }

    // Two requests that both read the row before it was frozen write one freeze entry, so the chain does not fork
    public function test_simultaneous_automatic_freezes_write_one_entry(): void
    {
        $s = Fixtures::submit();
        Database::getInstance()->query("UPDATE documents SET title = 'Tampered' WHERE id = :id", [':id' => $s['id']]);
        $readByBoth = $this->doc($s['id']);
        $before = $this->logCount($s['id']);

        $connection = Database::getInstance()->getConnection();
        foreach ([1, 2] as $request) {
            $connection->beginTransaction();
            PreActionIntegrityService::freezeTampered($readByBoth, "Request {$request}");
            $connection->commit();
        }

        $this->assertSame($before + 1, $this->logCount($s['id']));
        $this->assertSame('frozen', $this->doc($s['id'])['status']);
    }

    // An edited submission or decline date is reported by the Integrity Check and put back by Auto-resolve
    public function test_edited_dates_are_reported_and_restored(): void
    {
        $s = Fixtures::submit();
        Fixtures::advanceTo($s['id'], 'declined');
        $before = $this->doc($s['id']);
        $this->assertSame(0, IntegrityAudit::run($this->fx['users']['admin'])['live_state_errors_count']);

        Database::getInstance()->query("UPDATE documents SET created_at = '2020-01-01 00:00:00', declined_at = NULL WHERE id = :id", [':id' => $s['id']]);
        $this->assertSame([$s['tracking_code']], IntegrityAudit::run($this->fx['users']['admin'])['mismatched_document_tracking_codes']);

        (new DocumentWorkflowService())->autoResolveDocument($s['tracking_code'], $this->admin(), TestDatabase::PIN);
        $after = $this->doc($s['id']);
        foreach (['created_at', 'declined_at'] as $field) {
            $this->assertEqualsWithDelta(strtotime($before[$field]), strtotime($after[$field]), 60, $field);
        }
        $this->assertSame(0, IntegrityAudit::run($this->fx['users']['admin'])['live_state_errors_count']);
    }

    // An edited older entry stops the document, and recovery refuses because it cannot repair that entry
    public function test_an_edited_older_entry_stops_the_document_and_its_recovery(): void
    {
        $s = Fixtures::submit();
        Fixtures::advanceTo($s['id'], 'in_transit');
        Database::getInstance()->query("UPDATE document_logs SET remarks = 'edited' WHERE document_id = :id ORDER BY id LIMIT 1", [':id' => $s['id']]);

        try {
            (new DocumentWorkflowService())->scanDocument($s['tracking_code'], Fixtures::user('cash.unit'), TestDatabase::PIN);
            $this->fail('The action was accepted.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('failed integrity check', $e->getMessage());
        }
        $this->assertSame('frozen', $this->doc($s['id'])['status']);

        $this->expectExceptionMessage('cannot be trusted for recovery');
        (new DocumentWorkflowService())->autoResolveDocument($s['tracking_code'], $this->admin(), TestDatabase::PIN);
    }

    // A refused action is recorded with who tried it
    public function test_a_refused_action_is_recorded(): void
    {
        $s = Fixtures::submit();
        Fixtures::advanceTo($s['id'], 'in_transit');

        try {
            (new DocumentWorkflowService())->scanDocument($s['tracking_code'], Fixtures::user('personnel.unit'), TestDatabase::PIN);
        } catch (\Exception $e) {
            $this->assertStringContainsString('Action Denied', $e->getMessage());
        }

        $this->assertTrue(SystemAuditService::lookup('document_action_refused', ['document_id' => $s['id'], 'user_id' => $this->fx['users']['personnel.unit'], 'action' => 'process'])['found']);
    }

    // An action that finishes while the check is reading is not reported as a mismatch
    public function test_an_action_during_the_check_is_no_false_alarm(): void
    {
        $s = Fixtures::submit();
        Fixtures::advanceTo($s['id'], 'in_transit');
        $instance = new \ReflectionProperty(Database::class, 'instance');
        $connection = new \ReflectionProperty(Database::class, 'connection');
        $original = Database::getInstance();

        // Another request on its own connection receives the document, right after the check has read the documents
        $checking = (new \ReflectionClass(InterruptedDatabase::class))->newInstanceWithoutConstructor();
        $connection->setValue($checking, $original->getConnection());
        $checking->beforeLogs = function () use ($instance, $connection, $checking, $s): void {
            $other = (new \ReflectionClass(Database::class))->newInstanceWithoutConstructor();
            $connection->setValue($other, Database::openConnection());
            $instance->setValue(null, $other);
            (new DocumentWorkflowService())->scanDocument($s['tracking_code'], Fixtures::user('cash.unit'), TestDatabase::PIN);
            $instance->setValue(null, $checking);
        };
        $instance->setValue(null, $checking);
        try {
            $results = IntegrityAudit::run($this->fx['users']['admin']);
        } finally {
            $instance->setValue(null, $original);
        }

        $this->assertNull($checking->beforeLogs, 'Harness error: the action did not run during the check.');
        $this->assertSame('processing', $this->doc($s['id'])['status']);
        $this->assertSame([0, 0, 0], [$results['invalid_chain_seals'], $results['invalid_signatures'], $results['live_state_errors_count']]);
    }

    // The daily check notifies the administrators about a problem, and only then
    public function test_the_daily_check_notifies_administrators(): void
    {
        $s = Fixtures::submit();
        ChainSealService::sealExisting();
        AccountSealService::sealAll();
        $notices = fn () => (int) Database::getInstance()->query("SELECT COUNT(*) FROM notifications WHERE title = 'Integrity Check found a problem' AND user_id = :u", [':u' => $this->fx['users']['admin']])->fetchColumn();
        $daily = function (): void {
            $id = IntegrityCheckService::startOrAttach(null)['job_id'];
            (new IntegrityCheckJob($id))->handle();
            Database::getInstance()->query('DELETE FROM jobs');
        };

        $daily();
        $this->assertSame(0, $notices());

        Database::getInstance()->query("UPDATE documents SET title = 'edited' WHERE id = :id", [':id' => $s['id']]);
        $daily();
        $this->assertSame(1, $notices());
    }
}

/**
 * Runs a callback once, just before the Integrity Check reads the log entries.
 */
class InterruptedDatabase extends Database
{
    public ?\Closure $beforeLogs = null;

    public function query(string $sql, array $params = []): \PDOStatement
    {
        if ($this->beforeLogs !== null && str_starts_with($sql, 'SELECT dl.*')) {
            [$callback, $this->beforeLogs] = [$this->beforeLogs, null];
            $callback();
        }

        return parent::query($sql, $params);
    }
}
