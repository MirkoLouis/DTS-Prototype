<?php

namespace Tests\Workflow;

use App\Common\Database\Database;
use App\Common\Security\IntegrityKey;
use App\Modules\Integrity\ChainSealService;
use App\Modules\System\SystemAuditService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Fixtures;
use Tests\Support\IntegrityAudit;
use Tests\TestCase;

/**
 * scripts/seal-chains.php seals existing data once, never overwrites a seal without an explicit flag,
 * and refuses without a key or against another database. Always run here with APP_ENV=testing.
 */
#[Group('thesis-integrity')]
class SealChainsScriptTest extends TestCase
{
    // Three finished documents, then every seal removed to imitate data from before the chain seal
    private function unsealedDocuments(): array
    {
        $documents = [];
        foreach (['completed', 'in_transit', 'declined'] as $status) {
            $document = Fixtures::submit();
            Fixtures::advanceTo($document['id'], $status, ['Cash Unit']);
            $documents[] = $document;
        }
        Database::getInstance()->query('UPDATE document_logs SET seal = NULL');
        Database::getInstance()->query('UPDATE documents SET chain_seal = NULL');

        return $documents;
    }

    // Run the script as a subprocess against the test database; $extraEnv may override the key
    private function runScript(array $arguments = [], array $extraEnv = []): array
    {
        $command = array_merge([PHP_BINARY, BASE_PATH . '/scripts/seal-chains.php'], $arguments);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH, array_merge(getenv(), ['APP_ENV' => 'testing'], $extraEnv));
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), (string) $stdout, (string) $stderr];
    }

    // Every seal column of the database, for before/after comparison
    private function sealState(): array
    {
        $db = Database::getInstance();

        return [
            $db->query('SELECT id, seal FROM document_logs ORDER BY id')->fetchAll(),
            $db->query('SELECT id, chain_seal FROM documents ORDER BY id')->fetchAll(),
        ];
    }

    // Without its record in the audit log a removed seal would not count as tampering, so the script must not report success
    public function test_a_first_sealing_that_cannot_be_recorded_fails(): void
    {
        $this->unsealedDocuments();
        @unlink(SystemAuditService::path());
        // A directory where the log file should be makes every write fail
        mkdir(SystemAuditService::path(), 0777, true);
        try {
            [$exitCode, $stdout] = $this->runScript();
        } finally {
            rmdir(SystemAuditService::path());
        }

        $this->assertNotSame(0, $exitCode);
        $this->assertStringNotContainsString('Done.', $stdout);
        $this->assertFalse(ChainSealService::databaseIsSealed());

        // Running it again after the problem is fixed records the sealing
        $this->assertSame(0, $this->runScript()[0]);
        $this->assertTrue(ChainSealService::databaseIsSealed());
    }

    // Unsealed data gets sealed, the counts are printed, and the integrity check then reports every seal valid
    public function test_seals_unsealed_data(): void
    {
        $this->unsealedDocuments();
        $entryCount = (int) Database::getInstance()->query('SELECT COUNT(*) c FROM document_logs')->fetch()['c'];

        [$exit, $stdout] = $this->runScript();

        $this->assertSame(0, $exit, $stdout);
        $this->assertStringContainsString('Documents sealed: 3', $stdout);
        $this->assertStringContainsString("Entries sealed:   {$entryCount}", $stdout);
        $results = IntegrityAudit::run($this->fx['users']['admin']);
        $this->assertTrue($results['seal_configured']);
        $this->assertSame(0, $results['invalid_entry_seals']);
        $this->assertSame(0, $results['invalid_chain_seals']);
    }

    // A second run changes nothing
    public function test_second_run_changes_nothing(): void
    {
        $this->unsealedDocuments();
        $this->runScript();
        $after = $this->sealState();

        [$exit, $stdout] = $this->runScript();

        $this->assertSame(0, $exit, $stdout);
        $this->assertStringContainsString('Documents sealed: 0', $stdout);
        $this->assertStringContainsString('Entries sealed:   0', $stdout);
        $this->assertSame($after, $this->sealState());
    }

    // Without a configured key nothing is sealed
    public function test_refuses_without_a_key(): void
    {
        $this->unsealedDocuments();
        $before = $this->sealState();

        [$exit, , $stderr] = $this->runScript([], [IntegrityKey::TEST_OVERRIDE_VARIABLE => IntegrityKey::TEST_NO_KEY]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('APP_INTEGRITY_KEY', $stderr);
        $this->assertSame($before, $this->sealState());
    }

    // An existing seal is never overwritten: a tampered, already sealed document stays flagged and the exit code says so
    public function test_does_not_overwrite_an_existing_seal(): void
    {
        $documents = $this->unsealedDocuments();
        $this->runScript();
        $db = Database::getInstance();

        // Tamper one sealed document and append an entry without a seal to another
        $db->query("UPDATE documents SET status = 'processing' WHERE id = :id", [':id' => $documents[0]['id']]);
        $logs = $db->query('SELECT * FROM document_logs WHERE document_id = :id ORDER BY id', [':id' => $documents[1]['id']])->fetchAll();
        $db->query('INSERT INTO document_logs (document_id, action, hash, previous_hash, created_at) VALUES (:d, :a, :h, :p, NOW())', [':d' => $documents[1]['id'], ':a' => 'Received', ':h' => hash('sha256', 'x'), ':p' => end($logs)['hash']]);
        $before = $this->sealState();

        [$exit, $stdout] = $this->runScript();

        $this->assertSame(2, $exit, $stdout);
        $this->assertStringContainsString('Left untouched', $stdout);
        $this->assertStringContainsString('seal missing on a sealed database: review', $stdout);
        $this->assertStringContainsString($documents[1]['tracking_code'], $stdout);
        $this->assertSame($before, $this->sealState());
        $this->assertFalse(ChainSealService::documentSealIsValid($db->query('SELECT * FROM documents WHERE id = :id', [':id' => $documents[0]['id']])->fetch()));
    }

    // Overwriting needs the flag AND the database name; the flag alone refuses
    public function test_overwrite_flag_needs_the_database_name(): void
    {
        $documents = $this->unsealedDocuments();
        $this->runScript();
        $db = Database::getInstance();
        $db->query("UPDATE documents SET chain_seal = :seal WHERE id = :id", [':seal' => str_repeat('0', 64), ':id' => $documents[0]['id']]);
        $before = $this->sealState();

        // The flag alone refuses and changes nothing
        [$exit, , $stderr] = $this->runScript(['--overwrite-existing-seals']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('naming the database', $stderr);
        $this->assertSame($before, $this->sealState());

        // The flag with the configured database name overwrites
        [$exit, $stdout, $stderr] = $this->runScript(['--overwrite-existing-seals', '--database=' . \App\Common\Config\Config::get('database', 'dbname')]);
        $this->assertSame(0, $exit, $stdout . $stderr);
        $this->assertStringContainsString('WARNING', $stderr);
        $this->assertTrue(ChainSealService::documentSealIsValid($db->query('SELECT * FROM documents WHERE id = :id', [':id' => $documents[0]['id']])->fetch()));
    }

    // Overwriting does not accept a status that the signed entries contradict
    public function test_overwrite_refuses_an_edited_status(): void
    {
        $documents = $this->unsealedDocuments();
        $this->runScript();
        Database::getInstance()->query("UPDATE documents SET status = 'processing' WHERE id = :id", [':id' => $documents[0]['id']]);

        [$exit, $stdout] = $this->runScript(['--overwrite-existing-seals', '--database=' . \App\Common\Config\Config::get('database', 'dbname')]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString("REFUSED DOCUMENT {$documents[0]['tracking_code']}: the document's status is processing", $stdout);
    }

    // Chains that do not fully verify are refused and reported by tracking code and reason; the others are sealed
    #[\PHPUnit\Framework\Attributes\DataProvider('brokenChains')]
    public function test_refuses_to_seal_a_chain_that_does_not_verify(string $tactic, string $reason): void
    {
        $documents = $this->unsealedDocuments();
        $this->breakChain($tactic, $documents[0]['id']);

        [$exit, $stdout] = $this->runScript();

        $this->assertSame(2, $exit, $stdout);
        $this->assertStringContainsString("REFUSED DOCUMENT {$documents[0]['tracking_code']}: ", $stdout);
        $this->assertStringContainsString($reason, $stdout);
        $db = Database::getInstance();
        $this->assertNull($db->query('SELECT chain_seal FROM documents WHERE id = :id', [':id' => $documents[0]['id']])->fetch()['chain_seal']);
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) c FROM document_logs WHERE document_id = :id AND seal IS NOT NULL', [':id' => $documents[0]['id']])->fetch()['c']);
        $this->assertNotNull($db->query('SELECT chain_seal FROM documents WHERE id = :id', [':id' => $documents[1]['id']])->fetch()['chain_seal']);
    }

    /**
     * tactic => [tactic, text the reported reason contains]
     */
    public static function brokenChains(): array
    {
        $rows = [
            ['edited_entry', 'block hash'],
            ['rehashed_entry', 'signature'],
            ['broken_signature', 'signature'],
            ['broken_link', 'link'],
            ['state_hash_mismatch', 'state hash'],
            ['snapshot_mismatch', 'snapshot'],
        ];

        return array_combine(array_column($rows, 0), $rows);
    }

    // The same verification guards --overwrite-existing-seals
    public function test_overwrite_also_refuses_a_chain_that_does_not_verify(): void
    {
        $documents = $this->unsealedDocuments();
        $this->runScript();
        $this->breakChain('edited_entry', $documents[0]['id']);
        $before = $this->sealState();

        [$exit, $stdout] = $this->runScript(['--overwrite-existing-seals', '--database=' . \App\Common\Config\Config::get('database', 'dbname')]);

        $this->assertSame(2, $exit, $stdout);
        $this->assertStringContainsString("REFUSED DOCUMENT {$documents[0]['tracking_code']}", $stdout);
        $docs = Database::getInstance()->query('SELECT id, chain_seal FROM documents WHERE id = :id', [':id' => $documents[0]['id']])->fetchAll();
        $this->assertSame(array_values(array_filter($before[1], fn ($r) => $r['id'] == $documents[0]['id'])), $docs);
    }

    // A NULLed seal on an already sealed database is not sealed again; a reviewed exception can be sealed by tracking code
    public function test_nulled_seal_on_a_sealed_database_needs_review(): void
    {
        $documents = $this->unsealedDocuments();
        $this->runScript();
        $db = Database::getInstance();
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id ORDER BY id DESC LIMIT 1', [':id' => $documents[1]['id']]);
        $db->query('UPDATE documents SET chain_seal = NULL WHERE id = :id', [':id' => $documents[2]['id']]);
        $before = $this->sealState();

        // The default run reports both and seals neither
        [$exit, $stdout] = $this->runScript();
        $this->assertSame(2, $exit, $stdout);
        $this->assertStringContainsString("seal missing on a sealed database: review ({$documents[1]['tracking_code']})", $stdout);
        $this->assertStringContainsString("seal missing on a sealed database: review ({$documents[2]['tracking_code']})", $stdout);
        $this->assertSame($before, $this->sealState());

        // The narrow flag needs the database name
        [$exit] = $this->runScript(['--seal-documents=' . $documents[1]['tracking_code']]);
        $this->assertSame(1, $exit);
        $this->assertSame($before, $this->sealState());

        // With it, only the named document is sealed, with a warning and an audit record
        @unlink(\App\Modules\System\SystemAuditService::path());
        [$exit, $stdout, $stderr] = $this->runScript(['--seal-documents=' . $documents[1]['tracking_code'], '--database=' . \App\Common\Config\Config::get('database', 'dbname')]);
        $this->assertStringContainsString('WARNING', $stderr);
        $this->assertSame(0, $exit, $stdout . $stderr);
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) c FROM document_logs WHERE document_id = :id AND seal IS NULL', [':id' => $documents[1]['id']])->fetch()['c']);
        $this->assertNull($db->query('SELECT chain_seal FROM documents WHERE id = :id', [':id' => $documents[2]['id']])->fetch()['chain_seal']);
        $audit = (string) file_get_contents(\App\Modules\System\SystemAuditService::path());
        $this->assertStringContainsString('chain_seals_written', $audit);
        $this->assertStringContainsString($documents[1]['tracking_code'], $audit);
    }

    // A guest submission after the migration creates a sealed document; that must not stop the legacy documents from being sealed
    public function test_a_submission_after_the_migration_does_not_block_sealing_legacy_documents(): void
    {
        $this->unsealedDocuments();
        $newDocument = Fixtures::submit();

        [$exit, $stdout] = $this->runScript();

        $this->assertSame(0, $exit, $stdout);
        $this->assertStringContainsString('Documents sealed: 3', $stdout);
        $this->assertStringNotContainsString('seal missing', $stdout);
        $this->assertSame(0, (int) Database::getInstance()->query('SELECT COUNT(*) c FROM documents WHERE chain_seal IS NULL')->fetch()['c']);
        $this->assertNotNull($newDocument['id']);
    }

    // Once the database is recorded as sealed (system audit log), NULLing every seal does not make it look new: nothing is sealed, every document is reported
    public function test_all_seals_nulled_on_a_recorded_sealed_database_are_reported_not_sealed(): void
    {
        $documents = $this->unsealedDocuments();
        $this->runScript();
        $this->assertTrue(ChainSealService::databaseIsSealed());
        Database::getInstance()->query('UPDATE document_logs SET seal = NULL');
        Database::getInstance()->query('UPDATE documents SET chain_seal = NULL');
        $before = $this->sealState();

        [$exit, $stdout] = $this->runScript();

        $this->assertSame(2, $exit, $stdout);
        $this->assertStringContainsString('Documents sealed: 0', $stdout);
        foreach ($documents as $document) {
            $this->assertStringContainsString("seal missing on a sealed database: review ({$document['tracking_code']})", $stdout);
        }
        $this->assertSame($before, $this->sealState());

        // The reviewed-exception flag is the only way through
        [$exit, $stdout, $stderr] = $this->runScript(['--seal-missing-on-sealed-database', '--database=' . \App\Common\Config\Config::get('database', 'dbname')]);
        $this->assertSame(0, $exit, $stdout . $stderr);
        $this->assertStringContainsString('Documents sealed: 3', $stdout);
    }

    // An audit log that fails verification cannot prove the database was never sealed: it counts as sealed (fail closed)
    public function test_a_tampered_audit_log_counts_as_sealed(): void
    {
        $this->unsealedDocuments();
        \App\Modules\System\SystemAuditService::record('backup_requested', ['user_id' => 1]);
        $path = \App\Modules\System\SystemAuditService::path();
        file_put_contents($path, str_replace('backup_requested', 'backup_deleted__', (string) file_get_contents($path)));
        $this->assertTrue(ChainSealService::databaseIsSealed());
        $before = $this->sealState();

        [$exit, $stdout] = $this->runScript();

        $this->assertSame(2, $exit, $stdout);
        $this->assertStringContainsString('Documents sealed: 0', $stdout);
        $this->assertSame($before, $this->sealState());
    }

    // Apply one way of breaking a chain to a document whose seals have been removed
    private function breakChain(string $tactic, int $documentId): void
    {
        $db = Database::getInstance();
        $logs = $db->query('SELECT * FROM document_logs WHERE document_id = :id ORDER BY id', [':id' => $documentId])->fetchAll();
        $middle = $logs[intdiv(count($logs), 2)];
        $newest = end($logs);

        match ($tactic) {
            'edited_entry' => $db->query("UPDATE document_logs SET remarks = 'edited' WHERE id = :id", [':id' => $middle['id']]),
            'rehashed_entry' => $this->rehash($middle, ['remarks' => 'edited and re-hashed']),
            'broken_signature' => $this->rehash($newest, ['signature' => base64_encode(random_bytes(64))]),
            'broken_link' => $db->query("UPDATE document_logs SET previous_hash = 'broken' WHERE id = :id", [':id' => $newest['id']]),
            'state_hash_mismatch' => $db->query("UPDATE documents SET title = 'Edited title' WHERE id = :id", [':id' => $documentId]),
            'snapshot_mismatch' => $db->query("UPDATE document_logs SET document_snapshot = JSON_SET(document_snapshot, '$.title', 'Forged') WHERE id = :id", [':id' => $middle['id']]),
        };
    }

    // Change fields of an entry and recompute its block hash from the new values
    private function rehash(array $log, array $changes): void
    {
        $log = array_merge($log, $changes);
        $hash = \App\Modules\Integrity\HashChainService::chainHash(
            (int) $log['document_id'],
            $log['user_id'] !== null ? (int) $log['user_id'] : null,
            $log['action'],
            \App\Modules\Integrity\HashChainService::logTimestamp($log['created_at']),
            (string) $log['previous_hash'],
            (string) $log['document_state_hash'],
            (string) ($log['remarks'] ?? ''),
            (string) $log['signature']
        );
        Database::getInstance()->query('UPDATE document_logs SET remarks = :r, signature = :s, hash = :h WHERE id = :id', [':r' => $log['remarks'], ':s' => $log['signature'], ':h' => $hash, ':id' => $log['id']]);
    }

    // A database name that differs from the configured one is refused before anything is read or written
    public function test_refuses_a_database_name_mismatch(): void
    {
        $this->unsealedDocuments();
        $before = $this->sealState();

        [$exit, , $stderr] = $this->runScript(['--database=deped_dts']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('does not match the database configured', $stderr);
        $this->assertSame($before, $this->sealState());
    }

    // ---------------------------------------------------------------
    // Chain seal upgrade (v1 to v2, version 2.7.15)
    // ---------------------------------------------------------------

    // The name of the test database, as the script must be told
    private function databaseName(): string
    {
        return (string) \App\Common\Config\Config::get('database', 'dbname');
    }

    // Three finished documents sealed the way versions 2.7.12 to 2.7.14 did (v1 chain seals) and recorded as sealed
    private function databaseSealedWithV1(): array
    {
        $documents = [];
        foreach (['completed', 'in_transit', 'declined'] as $status) {
            $document = Fixtures::submit();
            Fixtures::advanceTo($document['id'], $status, ['Cash Unit']);
            $documents[] = $document;
        }
        $this->rewriteChainSealsAsV1();
        \App\Modules\System\SystemAuditService::record(ChainSealService::SEALED_EVENT, ['database' => $this->databaseName()]);

        return $documents;
    }

    // Replace every chain seal by its v1 value, produced through the v1 function
    private function rewriteChainSealsAsV1(): void
    {
        $db = Database::getInstance();
        foreach ($db->query('SELECT * FROM documents')->fetchAll() as $document) {
            [$newest, $count] = ChainSealService::chainHead((int) $document['id']);
            $db->query('UPDATE documents SET chain_seal = :seal WHERE id = :id', [':seal' => ChainSealService::chainSealV1($document, $newest, $count), ':id' => $document['id']]);
        }
    }

    // A document row by id
    private function documentRow(int $id): array
    {
        return Database::getInstance()->query('SELECT * FROM documents WHERE id = :id', [':id' => $id])->fetch();
    }

    // The arguments of the upgrade run
    private function upgradeArguments(): array
    {
        return ['--upgrade-chain-seals', '--database=' . $this->databaseName()];
    }

    // Until the upgrade has run, a v1 seal is neither tampering nor valid: the action is refused, nothing is frozen, the check counts it apart
    public function test_old_version_seals_are_refused_without_freezing_and_reported_apart(): void
    {
        $documents = $this->databaseSealedWithV1();
        $rowsBefore = array_map(fn ($document) => $this->documentRow($document['id']), $documents);
        $logsBefore = (int) Database::getInstance()->query('SELECT COUNT(*) c FROM document_logs')->fetch()['c'];

        // The pre-action check and a real workflow action throw the same exception family as "not sealed yet", with the instruction
        foreach ([
            fn () => \App\Modules\Integrity\PreActionIntegrityService::passes($rowsBefore[1]),
            fn () => (new \App\Modules\Documents\DocumentWorkflowService())->scanDocument($documents[1]['tracking_code'], Fixtures::user('cash.unit'), \Tests\Support\TestDatabase::PIN),
        ] as $call) {
            try {
                $call();
                $this->fail('A document on the old seal version must be refused.');
            } catch (\PHPUnit\Framework\AssertionFailedError $e) {
                throw $e;
            } catch (\App\Modules\Integrity\DocumentNotSealedException $e) {
                $this->assertSame('Seals need upgrading: an administrator must run php scripts/seal-chains.php --upgrade-chain-seals', $e->getMessage());
            }
        }

        // Nothing was frozen or written
        foreach ($documents as $index => $document) {
            $this->assertEquals($rowsBefore[$index], $this->documentRow($document['id']));
        }
        $this->assertSame($logsBefore, (int) Database::getInstance()->query('SELECT COUNT(*) c FROM document_logs')->fetch()['c']);

        // The integrity check reports them as "old version", not as mismatches, and not as unsealed
        $results = IntegrityAudit::run($this->fx['users']['admin']);
        $this->assertSame(3, $results['chain_seals_old_version']);
        $this->assertSame(0, $results['invalid_chain_seals']);
        $this->assertSame(0, $results['unsealed_documents']);
        $this->assertSame(0, $results['invalid_entry_seals']);

        // System Overview shows the count apart from the mismatches
        $client = \Tests\Support\HttpClient::start();
        $client->loginAs('admin');
        $this->assertStringContainsString('Chain seals on the old version', $client->get('/system-overview')['body']);

        // Recovery of a frozen document takes the same path: "upgrade first", no refusal record, nothing changed
        $admin = \App\Modules\Users\UserModel::findById($this->fx['users']['admin']);
        $workflow = new \App\Modules\Documents\DocumentWorkflowService();
        $workflow->freezeDocument($documents[1]['tracking_code'], $admin, \Tests\Support\TestDatabase::PIN);
        $this->rewriteChainSealsAsV1();
        $this->expectException(\App\Modules\Integrity\ChainSealsNeedUpgradeException::class);
        $workflow->unfreezeDocument($documents[1]['tracking_code'], $admin, \Tests\Support\TestDatabase::PIN);
    }

    // The upgrade converts every document whose v1 seal verifies, leaves entry seals alone, and a second run changes nothing
    public function test_upgrade_converts_v1_seals_and_is_idempotent(): void
    {
        $documents = $this->databaseSealedWithV1();
        $entrySealsBefore = $this->sealState()[0];

        [$exit, $stdout, $stderr] = $this->runScript($this->upgradeArguments());

        $this->assertSame(0, $exit, $stdout . $stderr);
        $this->assertStringContainsString('Chain seals upgraded to v2: 3', $stdout);
        $this->assertSame($entrySealsBefore, $this->sealState()[0]);
        foreach ($documents as $document) {
            $this->assertTrue(ChainSealService::documentSealIsValid($this->documentRow($document['id'])));
            $this->assertTrue(\App\Modules\Integrity\PreActionIntegrityService::passes($this->documentRow($document['id'])));
        }
        $results = IntegrityAudit::run($this->fx['users']['admin']);
        $this->assertSame(0, $results['chain_seals_old_version']);
        $this->assertSame(0, $results['invalid_chain_seals']);

        // The upgrade is recorded outside the database, with counts
        $this->assertTrue(ChainSealService::chainSealsUpgraded());
        $this->assertStringContainsString('"event":"chain_seals_upgraded"', (string) file_get_contents(\App\Modules\System\SystemAuditService::path()));
        $this->assertStringContainsString('"documents_upgraded":3', (string) file_get_contents(\App\Modules\System\SystemAuditService::path()));

        // A second run changes nothing
        $after = $this->sealState();
        [$exit, $stdout] = $this->runScript($this->upgradeArguments());
        $this->assertSame(0, $exit, $stdout);
        $this->assertStringContainsString('Chain seals upgraded to v2: 0', $stdout);
        $this->assertStringContainsString('Already on v2 (skipped):    3', $stdout);
        $this->assertSame($after, $this->sealState());
    }

    // A document edited before the upgrade so that its v1 seal no longer verifies is listed and left untouched (exit 2); the others are upgraded
    public function test_upgrade_lists_and_skips_a_document_that_does_not_verify(): void
    {
        $documents = $this->databaseSealedWithV1();
        Database::getInstance()->query("UPDATE documents SET status = 'processing' WHERE id = :id", [':id' => $documents[0]['id']]);
        $tamperedSeal = $this->documentRow($documents[0]['id'])['chain_seal'];

        [$exit, $stdout] = $this->runScript($this->upgradeArguments());

        $this->assertSame(2, $exit, $stdout);
        $this->assertStringContainsString('Chain seals upgraded to v2: 2', $stdout);
        $this->assertStringContainsString("LEFT UNTOUCHED {$documents[0]['tracking_code']}", $stdout);
        $this->assertSame($tamperedSeal, $this->documentRow($documents[0]['id'])['chain_seal']);
        $this->assertFalse(\App\Modules\Integrity\PreActionIntegrityService::passes($this->documentRow($documents[0]['id'])));
    }

    // Known limit, stated so the documentation stays honest: v1 never covered released_at, so an edit made BEFORE the upgrade cannot be seen by it
    public function test_a_release_date_edited_before_the_upgrade_is_sealed_as_it_is(): void
    {
        $documents = $this->databaseSealedWithV1();
        Database::getInstance()->query('UPDATE documents SET released_at = DATE_SUB(released_at, INTERVAL 1 DAY) WHERE id = :id', [':id' => $documents[0]['id']]);

        [$exit] = $this->runScript($this->upgradeArguments());

        $this->assertSame(0, $exit);
        $this->assertTrue(ChainSealService::documentSealIsValid($this->documentRow($documents[0]['id'])));
    }

    // After the upgrade a v1 seal is a mismatch everywhere (frozen by the policy, counted by the check), also when released_at was edited behind it
    public function test_after_the_upgrade_a_v1_seal_is_a_mismatch(): void
    {
        $documents = $this->databaseSealedWithV1();
        $this->runScript($this->upgradeArguments());
        $db = Database::getInstance();

        // Replay a v1 seal on the completed document after editing its release date
        $db->query('UPDATE documents SET released_at = DATE_SUB(released_at, INTERVAL 1 DAY) WHERE id = :id', [':id' => $documents[0]['id']]);
        $this->rewriteChainSealsAsV1();
        $row = $this->documentRow($documents[0]['id']);

        // The check counts exactly the three v1 seals as mismatches, none as "old version"
        $results = IntegrityAudit::run($this->fx['users']['admin']);
        $this->assertSame(0, $results['chain_seals_old_version']);
        $this->assertSame(3, $results['invalid_chain_seals']);

        // The policy freezes the document through the pre-action check
        $this->assertFalse(\App\Modules\Integrity\PreActionIntegrityService::passes($row));
        $connection = $db->getConnection();
        $connection->beginTransaction();
        $this->assertFalse((new \App\Modules\Documents\DocumentPolicy())->process(\App\Modules\Users\UserModel::findById($this->fx['users']['admin']), $row));
        $connection->commit();
        $this->assertSame('frozen', $this->documentRow($documents[0]['id'])['status']);
    }

    // After the upgrade was recorded the command upgrades nothing: a replayed v1 seal is listed for investigation (exit 2) and stays as it is
    public function test_the_command_after_the_upgrade_record_does_not_bless_a_replayed_v1_seal(): void
    {
        $documents = $this->databaseSealedWithV1();
        $this->runScript($this->upgradeArguments());
        Database::getInstance()->query('UPDATE documents SET released_at = DATE_SUB(released_at, INTERVAL 1 DAY) WHERE id = :id', [':id' => $documents[0]['id']]);
        $this->rewriteChainSealsAsV1();
        $before = $this->sealState();

        [$exit, $stdout] = $this->runScript($this->upgradeArguments());

        $this->assertSame(2, $exit, $stdout);
        $this->assertStringContainsString('Chain seals upgraded to v2: 0', $stdout);
        foreach ($documents as $document) {
            $this->assertStringContainsString("LEFT UNTOUCHED {$document['tracking_code']}: v1 seal after the upgrade was recorded: investigate", $stdout);
        }
        $this->assertSame($before, $this->sealState());
    }

    // A damaged audit log cannot say whether the upgrade happened: the command refuses and changes nothing
    public function test_the_command_refuses_with_a_damaged_audit_log(): void
    {
        $this->databaseSealedWithV1();
        $path = \App\Modules\System\SystemAuditService::path();
        file_put_contents($path, str_replace('database_sealed', 'database_sealed_', (string) file_get_contents($path)));
        $before = $this->sealState();

        [$exit, , $stderr] = $this->runScript($this->upgradeArguments());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('audit log does not verify', $stderr);
        $this->assertSame($before, $this->sealState());
    }

    // The audit log does not verify: a v1 seal is refused (not frozen, not blessed, not a mismatch) with its own message
    public function test_a_damaged_audit_log_refuses_a_v1_seal_without_freezing(): void
    {
        $documents = $this->databaseSealedWithV1();
        $path = \App\Modules\System\SystemAuditService::path();
        file_put_contents($path, str_replace('database_sealed', 'database_sealed_', (string) file_get_contents($path)));
        $row = $this->documentRow($documents[1]['id']);
        $admin = \App\Modules\Users\UserModel::findById($this->fx['users']['admin']);

        foreach ([
            fn () => \App\Modules\Integrity\PreActionIntegrityService::passes($row),
            fn () => (new \App\Modules\Documents\DocumentPolicy())->process($admin, $row),
        ] as $call) {
            try {
                $call();
                $this->fail('A v1 seal must be refused while the audit log does not verify.');
            } catch (\PHPUnit\Framework\AssertionFailedError $e) {
                throw $e;
            } catch (\App\Modules\Integrity\AuditLogDoesNotVerifyException $e) {
                $this->assertSame('The system audit log does not verify; seals cannot be upgraded until it is restored', $e->getMessage());
            }
        }
        $this->assertSame($row, $this->documentRow($documents[1]['id']));
        $this->assertSame('in_transit', $row['status']);

        // The integrity check counts it apart from the mismatches
        $results = IntegrityAudit::run($this->fx['users']['admin']);
        $this->assertSame(0, $results['invalid_chain_seals']);
        $this->assertSame(3, $results['chain_seals_old_version']);
    }

    // A first full sealing that meets v1 seals does not declare the database upgraded
    public function test_first_sealing_over_v1_seals_does_not_record_the_upgrade(): void
    {
        $this->databaseSealedWithV1();
        // Forget the sealed record, as when the audit log is new but the data carries v1 seals
        @unlink(\App\Modules\System\SystemAuditService::path());

        [$exit, $stdout] = $this->runScript();

        $this->assertStringContainsString('chain seals on the old version', $stdout);
        $this->assertFalse(ChainSealService::chainSealsUpgraded());
    }

    // The upgrade's UPDATE is a compare-and-set: a seal changed after it was read is reported, not overwritten
    public function test_upgrade_reports_a_concurrent_change(): void
    {
        $documents = $this->databaseSealedWithV1();
        $stale = [$this->documentRow($documents[1]['id'])];
        Database::getInstance()->query("UPDATE documents SET chain_seal = 'changed-meanwhile' WHERE id = :id", [':id' => $documents[1]['id']]);

        $stats = ['upgraded' => 0, 'already_current' => 0, 'untouched' => [], 'refused' => null];
        $method = new \ReflectionMethod(ChainSealService::class, 'upgradeBatch');
        $arguments = [$stale, true, &$stats];
        $method->invokeArgs(null, $arguments);

        $this->assertSame(0, $stats['upgraded']);
        $this->assertSame([[$documents[1]['tracking_code'], 'changed concurrently, run again']], $stats['untouched']);
        $this->assertSame('changed-meanwhile', $this->documentRow($documents[1]['id'])['chain_seal']);
    }

    // The first sealing by this version writes v2 seals and records that no v1 window exists
    public function test_first_sealing_records_the_chain_seals_as_current(): void
    {
        $this->unsealedDocuments();
        $this->assertFalse(ChainSealService::chainSealsUpgraded());

        [$exit, $stdout] = $this->runScript();

        $this->assertSame(0, $exit, $stdout);
        $this->assertTrue(ChainSealService::chainSealsUpgraded());
    }

    // The upgrade needs the database name, the right name and a key, and changes nothing without them
    public function test_upgrade_refusals(): void
    {
        $this->databaseSealedWithV1();
        $before = $this->sealState();

        [$exit, , $stderr] = $this->runScript(['--upgrade-chain-seals']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--database=', $stderr);

        [$exit, , $stderr] = $this->runScript(['--upgrade-chain-seals', '--database=deped_dts']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('does not match the database configured', $stderr);

        [$exit, , $stderr] = $this->runScript($this->upgradeArguments(), [IntegrityKey::TEST_OVERRIDE_VARIABLE => IntegrityKey::TEST_NO_KEY]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('APP_INTEGRITY_KEY', $stderr);

        $this->assertSame($before, $this->sealState());
        $this->assertFalse(ChainSealService::chainSealsUpgraded());
    }
}
