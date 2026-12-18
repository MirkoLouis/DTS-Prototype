<?php

namespace Tests\Http;

use App\Modules\Users\UserService;
use Tests\Support\HttpClient;
use Tests\TestCase;

/**
 * The users page filters: the role filter narrows by a real role and ignores anything else; the status filter lists
 * active accounts unless deactivated or all accounts are asked for.
 */
class UserListFilterTest extends TestCase
{
    // Fetch the users page as the admin with the given query string
    private function usersPage(string $query): array
    {
        $client = HttpClient::start();
        $client->loginAs('admin');

        return $client->get('/users' . $query);
    }

    // "All Roles" lists accounts of every role
    public function test_all_roles_filter_lists_every_role(): void
    {
        $body = $this->usersPage('?role=all')['body'];
        $this->assertStringContainsString('cash.unit', $body);
        $this->assertStringContainsString('records.unit', $body);
    }

    // A real role narrows the list to that role
    public function test_role_filter_narrows_to_one_role(): void
    {
        $body = $this->usersPage('?role=officer')['body'];
        $this->assertStringContainsString('records.unit', $body);
        $this->assertStringNotContainsString('cash.unit', $body);
    }

    // A value that is not a role is ignored instead of emptying the list
    public function test_unknown_role_value_is_ignored(): void
    {
        $response = $this->usersPage('?role=nonsense');
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('cash.unit', $response['body']);
    }

    // An array value (?role[]=a) is ignored too and never errors
    public function test_array_role_value_is_ignored(): void
    {
        $response = $this->usersPage('?role[]=staff');
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('cash.unit', $response['body']);
    }

    // A search narrows the list to matching accounts (name or username) instead of failing
    public function test_search_narrows_the_list(): void
    {
        $response = $this->usersPage('?search=cash');
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('cash.unit', $response['body']);
        $this->assertStringNotContainsString('records.unit', $response['body']);
    }

    // A search combined with a role filter applies both
    public function test_search_with_a_role_filter(): void
    {
        $response = $this->usersPage('?search=unit&role=officer');
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('records.unit', $response['body']);
        $this->assertStringNotContainsString('cash.unit', $response['body']);
    }

    // An array search value (?search[]=x) is ignored and never errors
    public function test_array_search_value_is_ignored(): void
    {
        $response = $this->usersPage('?search[]=cash');
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('records.unit', $response['body']);
    }

    // Deactivate the Cash Unit account, so the list has one deactivated account among active ones
    private function deactivateCash(): void
    {
        (new UserService())->deactivate($this->fx['users']['cash.unit'], $this->fx['users']['admin']);
    }

    // Without a status the list holds active accounts only
    public function test_list_shows_only_active_accounts_by_default(): void
    {
        $this->deactivateCash();

        $body = $this->usersPage('')['body'];

        $this->assertStringContainsString('records.unit', $body);
        $this->assertStringNotContainsString('cash.unit', $body);
    }

    // "Deactivated" lists deactivated accounts only, and the filter keeps that choice selected
    public function test_deactivated_status_lists_only_deactivated_accounts(): void
    {
        $this->deactivateCash();

        $body = $this->usersPage('?status=deactivated')['body'];

        $this->assertStringContainsString('cash.unit', $body);
        $this->assertStringNotContainsString('records.unit', $body);
        $this->assertMatchesRegularExpression('/<option value="deactivated" selected\s*>/', $body);
    }

    // "All" lists both kinds
    public function test_all_status_lists_active_and_deactivated_accounts(): void
    {
        $this->deactivateCash();

        $body = $this->usersPage('?status=all')['body'];

        $this->assertStringContainsString('cash.unit', $body);
        $this->assertStringContainsString('records.unit', $body);
    }

    // An unknown or array status falls back to active accounts and never errors
    public function test_invalid_status_falls_back_to_active_accounts(): void
    {
        $this->deactivateCash();

        foreach (['?status=nonsense', '?status[]=all'] as $query) {
            $response = $this->usersPage($query);
            $this->assertSame(200, $response['status'], $query);
            $this->assertStringContainsString('records.unit', $response['body'], $query);
            $this->assertStringNotContainsString('cash.unit', $response['body'], $query);
        }
    }

    // Status, role and search apply together
    public function test_status_combines_with_role_and_search(): void
    {
        $this->deactivateCash();

        $matching = $this->usersPage('?status=deactivated&role=staff&search=cash')['body'];
        $otherRole = $this->usersPage('?status=deactivated&role=officer&search=cash')['body'];

        $this->assertStringContainsString('cash.unit', $matching);
        $this->assertStringNotContainsString('cash.unit', $otherRole);
    }

    // The status select starts on "Active", so the form shows what the list holds
    public function test_status_select_starts_on_active(): void
    {
        $this->assertMatchesRegularExpression('/<option value="active" selected\s*>/', $this->usersPage('')['body']);
    }
}
