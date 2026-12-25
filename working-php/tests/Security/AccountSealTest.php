<?php

namespace Tests\Security;

use App\Modules\System\SystemAuditService;
use App\Common\Database\Database;
use App\Modules\Integrity\AccountSealService;
use App\Modules\Documents\DocumentWorkflowService;
use App\Modules\Integrity\DigitalSignatureService;
use App\Modules\Integrity\HashChainService;
use App\Modules\Integrity\SigningKeyNotVerifiedException;
use Tests\Support\TestDatabase;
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

    // The message an action is refused with
    private function refusal(callable $action): string
    {
        try {
            $action();
        } catch (\Exception $e) {
            return $e->getMessage();
        }

        return 'accepted';
    }

    // Change one user's key periods with SQL; the next request would read them fresh
    private function changeKeyPeriod(string $username, string $set): void
    {
        Database::getInstance()->query("UPDATE user_public_key_histories SET {$set} WHERE user_id = :u", [':u' => $this->fx['users'][$username]]);
        DigitalSignatureService::clearKeyCache();
    }

    private function documentStatus(int $documentId): string
    {
        return Database::getInstance()->query('SELECT status FROM documents WHERE id = :id', [':id' => $documentId])->fetchColumn();
    }

    // A changed key says nothing about the documents it signed: they are refused, not frozen, and work again once it is back
    public function test_a_changed_key_does_not_freeze_the_documents_it_signed(): void
    {
        $document = Fixtures::submit();
        Fixtures::advanceTo($document['id'], 'in_transit');
        $service = new DocumentWorkflowService();
        $service->freezeDocument($document['tracking_code'], Fixtures::user('admin'), TestDatabase::PIN);
        AccountSealService::sealAll();
        $period = Database::getInstance()->query('SELECT activated_at FROM user_public_key_histories WHERE user_id = :u', [':u' => $this->fx['users']['records.unit']])->fetchColumn();
        $unfreeze = fn () => $service->unfreezeDocument($document['tracking_code'], Fixtures::user('admin'), TestDatabase::PIN);
        $receive = fn () => $service->scanDocument($document['tracking_code'], Fixtures::user('cash.unit'), TestDatabase::PIN);

        $this->changeKeyPeriod('records.unit', "activated_at = '2001-01-01 00:00:00'");
        $this->assertSame(SigningKeyNotVerifiedException::KEY_MESSAGE, $this->refusal($unfreeze));

        $this->changeKeyPeriod('records.unit', "activated_at = '{$period}'");
        $unfreeze();
        $this->changeKeyPeriod('records.unit', "activated_at = '2001-01-01 00:00:00'");
        $this->assertSame(SigningKeyNotVerifiedException::KEY_MESSAGE, $this->refusal($receive));
        $this->assertSame('in_transit', $this->documentStatus($document['id']));

        $this->changeKeyPeriod('records.unit', "activated_at = '{$period}'");
        $receive();
        $this->assertSame('processing', $this->documentStatus($document['id']));
    }

    // A PIN set while the clock was ahead cannot sign an entry that would never verify: nothing is written
    public function test_an_entry_that_would_not_verify_is_not_written(): void
    {
        $document = Fixtures::submit();
        $this->changeKeyPeriod('records.unit', 'activated_at = NOW() + INTERVAL 5 MINUTE');

        $this->assertSame(HashChainService::SIGNATURE_REFUSAL, $this->refusal(fn () => Fixtures::advanceTo($document['id'], 'in_transit')));

        $this->assertSame('pending', $this->documentStatus($document['id']));
        $this->assertSame(1, (int) Database::getInstance()->query('SELECT COUNT(*) FROM document_logs')->fetchColumn());
    }

    // A PIN reset that lands after the action has read its data is noticed when the action signs
    public function test_a_pin_reset_during_an_action_refuses_the_signature(): void
    {
        $document = Fixtures::submit();
        $officer = $this->fx['users']['records.unit'];
        $db = Database::getInstance();
        $db->getConnection()->beginTransaction();
        $row = $db->query('SELECT * FROM documents WHERE id = :id', [':id' => $document['id']])->fetch();

        // Another request, on its own connection
        Database::openConnection()->exec("UPDATE user_public_key_histories SET deactivated_at = NOW() WHERE user_id = {$officer}");
        sleep(2);
        $message = $this->refusal(fn () => HashChainService::createLog($document['id'], $officer, 'Received', '', $row, TestDatabase::PIN));
        $db->getConnection()->rollBack();

        $this->assertSame(HashChainService::SIGNATURE_REFUSAL, $message);
    }

    // Only a backup from before the first sealing may hold accounts without a seal
    public function test_which_backups_predate_the_sealing(): void
    {
        $this->assertFalse(AccountSealService::predatesSealing(null));
        AccountSealService::sealAll();

        $this->assertTrue(AccountSealService::predatesSealing(null));
        $this->assertTrue(AccountSealService::predatesSealing(['created_at' => date(DATE_ATOM, time() - 3600)]));
        $this->assertFalse(AccountSealService::predatesSealing(['created_at' => date(DATE_ATOM, time() + 1)]));
        $this->assertFalse(AccountSealService::predatesSealing([]));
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
