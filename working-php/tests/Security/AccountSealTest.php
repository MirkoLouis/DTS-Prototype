<?php

namespace Tests\Security;

use App\Modules\System\SystemAuditService;
use App\Common\Database\Database;
use App\Modules\Integrity\AccountSealService;
use App\Modules\Integrity\DigitalSignatureService;
use App\Modules\Users\UserCredentialService;
use App\Modules\Users\UserService;
use Tests\Support\Fixtures;
use Tests\Support\IntegrityAudit;
use Tests\TestCase;

/**
 * Account seals: once the accounts are sealed, a role, credential or signing key written straight into the database is
 * refused and reported, while changes made by the application stay valid.
 */
class AccountSealTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DigitalSignatureService::clearKeyCache();
    }

    // The full users row of a username
    private function account(string $username): array
    {
        return Database::getInstance()->query('SELECT * FROM users WHERE email = :e', [':e' => $username])->fetch();
    }

    // Add a signing key for a user with plain SQL, as someone with database access would, and return it
    private function plantKey(string $username): string
    {
        $key = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        Database::getInstance()->query(
            'INSERT INTO user_public_key_histories (user_id, public_key, activated_at) VALUES (:u, :k, :a)',
            [':u' => $this->fx['users'][$username], ':k' => $key, ':a' => '2001-01-01 00:00:00']
        );
        DigitalSignatureService::clearKeyCache();

        return $key;
    }

    // Until the accounts are sealed, accounts without a seal keep working (an updated installation)
    public function test_nothing_is_enforced_before_the_first_sealing(): void
    {
        $this->assertFalse(AccountSealService::isEnforced());
        $this->assertTrue(AccountSealService::accountIsTrusted($this->account('admin')));
        $this->assertSame(['enforced' => false, 'accounts' => [], 'keys' => []], AccountSealService::audit());
    }

    // Each protected column, changed or stripped with SQL, makes the account untrusted
    public function test_a_change_made_with_sql_is_refused_and_reported(): void
    {
        AccountSealService::sealAll();
        $this->assertTrue(AccountSealService::accountIsTrusted($this->account('cash.unit')));

        $changes = ["name = 'Someone Else'", "role = 'admin'", 'department_id = NULL', "password = 'x'", "private_key = 'x'", 'security_key_set_at = NULL', 'account_seal = NULL'];
        foreach ($changes as $change) {
            Database::getInstance()->query("UPDATE users SET {$change} WHERE email = 'cash.unit'");
            $this->assertFalse(AccountSealService::accountIsTrusted($this->account('cash.unit')), $change);
            AccountSealService::seal($this->fx['users']['cash.unit']);
        }

        Database::getInstance()->query("UPDATE users SET role = 'officer' WHERE email = 'cash.unit'");
        $this->assertSame(['cash.unit'], IntegrityAudit::run($this->fx['users']['admin'])['account_seals']['accounts']);
    }

    // A planted key would win as the newest one; with seals it is left out and the real key still verifies
    public function test_a_planted_signing_key_is_ignored(): void
    {
        $document = Fixtures::submit();
        Fixtures::advanceTo($document['id'], 'processing');
        $cash = $this->fx['users']['cash.unit'];
        $realKey = DigitalSignatureService::publicKeyAt($cash, date('Y-m-d H:i:s'));
        AccountSealService::sealAll();

        $planted = $this->plantKey('cash.unit');

        $this->assertNotSame($planted, $realKey);
        $this->assertSame($realKey, DigitalSignatureService::publicKeyAt($cash, date('Y-m-d H:i:s')));
        $results = IntegrityAudit::run($this->fx['users']['admin']);
        $this->assertSame(['cash.unit'], $results['account_seals']['keys']);
        $this->assertSame(0, $results['invalid_signatures']);
    }

    // The application's own changes re-seal the account
    public function test_changes_by_the_application_stay_trusted(): void
    {
        AccountSealService::sealAll();
        $cash = $this->fx['users']['cash.unit'];

        (new UserService())->deactivate($cash, $this->fx['users']['admin']);
        (new UserService())->reactivate($cash, $this->fx['users']['admin']);
        (new UserCredentialService())->reset($cash, UserCredentialService::TARGET_BOTH, $this->fx['users']['admin']);

        $this->assertSame(['enforced' => true, 'accounts' => [], 'keys' => []], AccountSealService::audit());
    }

    // A legitimate change must not seal an edit made with SQL before it
    public function test_a_change_does_not_seal_an_earlier_edit(): void
    {
        AccountSealService::sealAll();
        Database::getInstance()->query("UPDATE users SET role = 'admin' WHERE email = 'cash.unit'");

        try {
            (new UserCredentialService())->reset($this->fx['users']['cash.unit'], UserCredentialService::TARGET_PASSWORD, $this->fx['users']['admin']);
            $this->fail('The reset was accepted.');
        } catch (\DomainException $e) {
            $this->assertSame(AccountSealService::REFUSAL, $e->getMessage());
        }
        $this->assertFalse(AccountSealService::accountIsTrusted($this->account('cash.unit')));
        $this->assertFalse(Database::getInstance()->getConnection()->inTransaction());
    }

    // After a restore only rows without a seal are sealed; a wrong seal stays wrong
    public function test_sealing_missing_seals_leaves_wrong_ones(): void
    {
        AccountSealService::sealAll();
        Database::getInstance()->query("UPDATE users SET account_seal = NULL WHERE email = 'cash.unit'");
        Database::getInstance()->query("UPDATE users SET role = 'admin' WHERE email = 'personnel.unit'");

        $this->assertSame(1, AccountSealService::sealAll(true));

        $this->assertSame(['personnel.unit'], AccountSealService::audit()['accounts']);
    }

    // Without its audit record the sealing is not enforced, so it must not report success; a retry works
    public function test_sealing_that_cannot_be_recorded_fails_and_can_be_repeated(): void
    {
        mkdir(SystemAuditService::path(), 0777, true);
        try {
            AccountSealService::sealAll();
            $this->fail('The sealing reported success without a record.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot open', $e->getMessage());
        } finally {
            rmdir(SystemAuditService::path());
        }
        $this->assertFalse(AccountSealService::isEnforced());

        AccountSealService::sealAll();
        $this->assertTrue(AccountSealService::isEnforced());
    }

    // A damaged audit log must not switch the seals off
    public function test_a_damaged_audit_log_keeps_the_seals_enforced(): void
    {
        AccountSealService::sealAll();
        file_put_contents(SystemAuditService::path(), "damaged\n");
        Database::getInstance()->query("UPDATE users SET role = 'admin' WHERE email = 'cash.unit'");

        $this->assertFalse(AccountSealService::accountIsTrusted($this->account('cash.unit')));
        $this->assertTrue(AccountSealService::accountIsTrusted($this->account('admin')));
    }
}
