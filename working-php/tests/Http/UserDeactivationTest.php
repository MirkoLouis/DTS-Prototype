<?php

namespace Tests\Http;

use Tests\Support\TestDatabase;
use App\Modules\System\SystemAuditService;
use App\Common\Database\Database;
use App\Modules\Users\UserService;
use Tests\Support\Fixtures;
use Tests\Support\HttpClient;
use Tests\Support\IntegrityAudit;
use Tests\TestCase;

/**
 * The users page deactivates and reactivates accounts; it never deletes them.
 */
class UserDeactivationTest extends TestCase
{
    // Read a user's deactivated_at value, or false when the row is gone
    private function deactivatedAt(int $userId): string|null|false
    {
        $row = Database::getInstance()->query('SELECT deactivated_at FROM users WHERE id = :id', [':id' => $userId])->fetch();

        return $row ? $row['deactivated_at'] : false;
    }

    // Sign in as the admin and open the users page so the CSRF token is current
    private function admin(): HttpClient
    {
        $client = HttpClient::start();
        $client->loginAs('admin');
        $client->get('/users');

        return $client;
    }

    // Delete deactivates; the user's signed entries keep their author and the audit stays at 100 %
    public function test_delete_route_deactivates_and_chain_stays_verifiable(): void
    {
        $document = Fixtures::submit();
        Fixtures::advanceTo($document['id'], 'completed', ['Cash Unit']);
        $cash = $this->fx['users']['cash.unit'];
        $signedBefore = (int) Database::getInstance()->query('SELECT COUNT(*) c FROM document_logs WHERE user_id = :u', [':u' => $cash])->fetch()['c'];

        $response = $this->admin()->post("/users/{$cash}/delete", ['pin' => \Tests\Support\TestDatabase::PIN]);

        $this->assertSame(302, $response['status']);
        $this->assertStringEndsWith('/users', $response['headers']['location']);
        $this->assertIsString($this->deactivatedAt($cash));
        $signedAfter = (int) Database::getInstance()->query('SELECT COUNT(*) c FROM document_logs WHERE user_id = :u', [':u' => $cash])->fetch()['c'];
        $this->assertGreaterThan(0, $signedBefore);
        $this->assertSame($signedBefore, $signedAfter);

        $results = IntegrityAudit::run($this->fx['users']['admin']);
        $this->assertEquals(100.0, $results['verified_percentage']);
        $this->assertSame(0, $results['invalid_signatures']);
    }

    // The admin cannot deactivate their own account
    public function test_admin_cannot_deactivate_self(): void
    {
        $adminId = $this->fx['users']['admin'];
        $client = $this->admin();

        $client->post("/users/{$adminId}/delete", ['pin' => \Tests\Support\TestDatabase::PIN]);

        $this->assertNull($this->deactivatedAt($adminId));
        $this->assertStringContainsString('You cannot deactivate your own account.', $client->get('/users')['body']);
    }

    // Staff cannot reach the deactivate route
    public function test_staff_cannot_deactivate(): void
    {
        $personnel = $this->fx['users']['personnel.unit'];
        $client = HttpClient::start();
        $client->loginAs('cash.unit');

        $response = $client->post("/users/{$personnel}/delete", ['pin' => \Tests\Support\TestDatabase::PIN]);

        // Refused by the admin guard (not by a CSRF failure), and nothing changed
        $this->assertSame(403, $response['status']);
        $this->assertNull($this->deactivatedAt($personnel));
    }

    // Staff cannot reach the reactivate route
    public function test_staff_cannot_reactivate(): void
    {
        $personnel = $this->fx['users']['personnel.unit'];
        (new UserService())->deactivate($personnel, $this->fx['users']['admin']);
        $client = HttpClient::start();
        $client->loginAs('cash.unit');

        $response = $client->post("/users/{$personnel}/reactivate", ['pin' => \Tests\Support\TestDatabase::PIN]);

        $this->assertSame(403, $response['status']);
        $this->assertIsString($this->deactivatedAt($personnel));
    }

    // The RESTful DELETE route carries no PIN, so it is refused
    public function test_delete_method_without_a_pin_is_refused(): void
    {
        $cash = $this->fx['users']['cash.unit'];

        $response = $this->admin()->delete("/users/{$cash}");

        $this->assertSame(302, $response['status']);
        $this->assertNull($this->deactivatedAt($cash));
    }

    // Deactivated rows show a badge and a Reactivate action instead of Deactivate
    public function test_users_list_shows_deactivated_with_reactivate(): void
    {
        $cash = $this->fx['users']['cash.unit'];
        (new UserService())->deactivate($cash, $this->fx['users']['admin']);

        $body = $this->admin()->get('/users?status=deactivated')['body'];

        $this->assertStringContainsString('uppercase">Deactivated</span>', $body);
        $this->assertStringContainsString("action=\"/users/{$cash}/reactivate\"", $body);
        $this->assertStringNotContainsString("action=\"/users/{$cash}/delete\"", $body);
    }

    // Reactivate clears the deactivation
    public function test_reactivate_restores_account(): void
    {
        $cash = $this->fx['users']['cash.unit'];
        (new UserService())->deactivate($cash, $this->fx['users']['admin']);

        $response = $this->admin()->post("/users/{$cash}/reactivate", ['pin' => \Tests\Support\TestDatabase::PIN]);

        $this->assertSame(302, $response['status']);
        $this->assertNull($this->deactivatedAt($cash));
    }

    // After deactivating, the message says where the account went, because the default list no longer shows it
    public function test_deactivation_message_names_the_status_filter(): void
    {
        $client = $this->admin();

        $client->post("/users/{$this->fx['users']['cash.unit']}/delete", ['pin' => \Tests\Support\TestDatabase::PIN]);
        $body = $client->get('/users')['body'];

        $this->assertStringContainsString('Deactivated status filter', $body);
        $this->assertStringNotContainsString('cash.unit', $body);
    }

    // A username held by a deactivated account is refused with a message saying so, on create and on edit
    public function test_username_of_a_deactivated_account_is_refused_with_the_reason(): void
    {
        $departmentId = (int) Database::getInstance()->query("SELECT id FROM departments WHERE name = 'Cash Unit'")->fetch()['id'];
        (new UserService())->deactivate($this->fx['users']['cash.unit'], $this->fx['users']['admin']);
        $client = $this->admin();
        $account = ['name' => 'New Cashier', 'email' => 'cash.unit', 'role' => 'staff', 'department_id' => $departmentId];

        foreach (['/users', "/users/{$this->fx['users']['personnel.unit']}/update"] as $path) {
            $response = $client->post($path, $account);
            $this->assertSame(302, $response['status'], $path);
            $this->assertStringContainsString('already in use by a deactivated account', $client->get($response['headers']['location'])['body'], $path);
        }
        $accounts = Database::getInstance()->query("SELECT COUNT(*) c FROM users WHERE email = 'cash.unit'")->fetch()['c'];
        $this->assertSame(1, (int) $accounts);
    }

    // Creating, editing, deactivating and reactivating all need the admin's own PIN
    public function test_account_changes_need_the_admins_pin(): void
    {
        $cash = $this->fx['users']['cash.unit'];
        $personnel = $this->fx['users']['personnel.unit'];
        (new UserService())->deactivate($personnel, $this->fx['users']['admin']);
        $client = $this->admin();
        $account = ['name' => 'Sneaky', 'email' => 'sneaky', 'role' => 'admin', 'pin' => 'wrong-pin-1'];

        foreach (['/users' => $account, "/users/{$cash}/update" => $account, "/users/{$cash}/delete" => [], "/users/{$personnel}/reactivate" => ['pin' => '']] as $path => $fields) {
            $client->get('/users');
            $this->assertSame(302, $client->post($path, $fields)['status'], $path);
        }

        $this->assertSame(0, (int) Database::getInstance()->query("SELECT COUNT(*) FROM users WHERE email = 'sneaky'")->fetchColumn());
        $this->assertNull($this->deactivatedAt($cash));
        $this->assertIsString($this->deactivatedAt($personnel));
    }

    // Each change is recorded in the system audit log with who made it; an edit names what changed
    public function test_account_changes_are_recorded(): void
    {
        $cash = $this->fx['users']['cash.unit'];
        $admin = $this->fx['users']['admin'];
        $pin = ['pin' => TestDatabase::PIN];
        $client = $this->admin();

        $client->post('/users', ['name' => 'Second Admin', 'email' => 'second.admin', 'role' => 'admin'] + $pin);
        $client->get('/users');
        $client->post("/users/{$cash}/update", ['name' => 'Cash Unit Staff', 'email' => 'cash.unit', 'role' => 'admin'] + $pin);
        $client->get('/users');
        $client->post("/users/{$cash}/delete", $pin);
        $client->get('/users');
        $client->post("/users/{$cash}/reactivate", $pin);

        $this->assertTrue(SystemAuditService::lookup('user_created', ['username' => 'second.admin', 'role' => 'admin', 'user_id' => $admin])['found']);
        $this->assertTrue(SystemAuditService::lookup('user_deactivated', ['target_user_id' => $cash, 'user_id' => $admin])['found']);
        $this->assertTrue(SystemAuditService::lookup('user_reactivated', ['target_user_id' => $cash, 'user_id' => $admin])['found']);
        $updated = array_values(array_filter(array_map(fn ($line) => json_decode($line, true), file(SystemAuditService::path())), fn ($entry) => $entry['event'] === 'user_updated'));
        $this->assertCount(1, $updated);
        $this->assertSame(['staff', 'admin'], $updated[0]['data']['changes']['role']);
        $this->assertArrayNotHasKey('name', $updated[0]['data']['changes']);
    }

    // An edit that is undone because the account cannot be sealed leaves no event behind (here: the migration was not run)
    public function test_an_edit_that_cannot_be_sealed_is_not_recorded(): void
    {
        $cash = $this->fx['users']['cash.unit'];
        $client = $this->admin();
        $client->get('/users');
        Database::getInstance()->query('ALTER TABLE users DROP COLUMN account_seal');

        $client->post("/users/{$cash}/update", ['name' => 'Cash Unit Staff', 'email' => 'cash.unit', 'role' => 'admin', 'pin' => TestDatabase::PIN]);

        $this->assertFalse(SystemAuditService::lookup('user_updated', ['target_user_id' => $cash])['found']);
        $this->assertSame('staff', Database::getInstance()->query('SELECT role FROM users WHERE id = :id', [':id' => $cash])->fetchColumn());
        $this->assertStringContainsString('An unexpected error occurred', $client->get('/users')['body']);
    }
}
