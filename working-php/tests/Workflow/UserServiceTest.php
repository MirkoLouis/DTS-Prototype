<?php

namespace Tests\Workflow;

use App\Common\Database\Database;
use App\Modules\System\SystemAuditService;
use App\Modules\Users\UserCredentialService;
use App\Modules\Users\UserService;
use Tests\TestCase;

/**
 * Deactivation and reactivation rules of user accounts.
 */
class UserServiceTest extends TestCase
{
    // Read a user's deactivated_at value
    private function deactivatedAt(int $userId): ?string
    {
        return Database::getInstance()->query('SELECT deactivated_at FROM users WHERE id = :id', [':id' => $userId])->fetch()['deactivated_at'];
    }

    // A second deactivation keeps the original timestamp
    public function test_deactivate_sets_timestamp_once(): void
    {
        $cash = $this->fx['users']['cash.unit'];
        $admin = $this->fx['users']['admin'];
        $service = new UserService();

        $service->deactivate($cash, $admin);
        $this->assertNotNull($this->deactivatedAt($cash));

        // Pin a known first timestamp, then deactivate again
        Database::getInstance()->query("UPDATE users SET deactivated_at = '2026-01-01 00:00:00' WHERE id = :id", [':id' => $cash]);
        $service->deactivate($cash, $admin);
        $this->assertSame('2026-01-01 00:00:00', $this->deactivatedAt($cash));
    }

    // Nobody can deactivate their own account
    public function test_deactivating_self_throws(): void
    {
        $admin = $this->fx['users']['admin'];

        try {
            (new UserService())->deactivate($admin, $admin);
            $this->fail('Expected a DomainException.');
        } catch (\DomainException $e) {
            $this->assertSame('You cannot deactivate your own account.', $e->getMessage());
        }
        $this->assertNull($this->deactivatedAt($admin));
    }

    // Reactivation clears the timestamp
    public function test_reactivate_clears_timestamp(): void
    {
        $cash = $this->fx['users']['cash.unit'];
        $service = new UserService();

        $service->deactivate($cash, $this->fx['users']['admin']);
        $service->reactivate($cash, $this->fx['users']['admin']);

        $this->assertNull($this->deactivatedAt($cash));
    }

    // A change that cannot be recorded in the system audit log does not happen
    public function test_a_change_without_an_audit_record_is_undone(): void
    {
        $cash = $this->fx['users']['cash.unit'];
        mkdir(\App\Modules\System\SystemAuditService::path(), 0777, true);

        try {
            (new UserService())->deactivate($cash, $this->fx['users']['admin']);
            $this->fail('The account was deactivated without a record.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot open', $e->getMessage());
        } finally {
            rmdir(\App\Modules\System\SystemAuditService::path());
        }

        $this->assertNull(Database::getInstance()->query('SELECT deactivated_at FROM users WHERE id = :id', [':id' => $cash])->fetchColumn());
    }

    // A change that is undone because the account cannot be sealed leaves no event behind (here: the migration was not run)
    public function test_a_change_that_cannot_be_sealed_is_not_recorded(): void
    {
        $admin = $this->fx['users']['admin'];
        $cash = $this->fx['users']['cash.unit'];
        $personnel = $this->fx['users']['personnel.unit'];
        (new UserService())->deactivate($personnel, $admin);
        $recordedBefore = file_get_contents(SystemAuditService::path());
        Database::getInstance()->query('ALTER TABLE users DROP COLUMN account_seal');

        $changes = [
            'deactivate' => fn () => (new UserService())->deactivate($cash, $admin),
            'reactivate' => fn () => (new UserService())->reactivate($personnel, $admin),
            'reset' => fn () => (new UserCredentialService())->reset($cash, UserCredentialService::TARGET_PIN, $admin),
        ];
        foreach ($changes as $name => $change) {
            try {
                $change();
                $this->fail("{$name} succeeded without a seal.");
            } catch (\PDOException $e) {
                $this->assertStringContainsString('account_seal', $e->getMessage(), $name);
            }
            $this->assertSame($recordedBefore, file_get_contents(SystemAuditService::path()), $name);
        }

        $this->assertNull($this->deactivatedAt($cash));
        $this->assertNotNull($this->deactivatedAt($personnel));
    }
}
