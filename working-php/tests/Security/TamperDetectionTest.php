<?php

namespace Tests\Security;

use App\Common\Database\Database;
use App\Modules\Integrity\DigitalSignatureService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\Fixtures;
use Tests\Support\IntegrityAudit;
use Tests\Support\Tamper;
use Tests\Support\TamperDetection;
use Tests\Support\TamperMatrix;
use Tests\TestCase;

/**
 * Shared tamper matrix and detection: the matrix rows, the set of documents an audit may flag, and the recomputation of cut lists.
 */
#[Group('thesis-integrity')]
class TamperDetectionTest extends TestCase
{
    private const ROUTE = ['Cash Unit', 'Personnel Unit'];

    protected function setUp(): void
    {
        parent::setUp();

        // Checkpoints of earlier cases refer to documents of a dropped database
        foreach (glob(ChainCheckpointJob::directory() . '/checkpoint-*.json') ?: [] as $file) {
            @unlink($file);
        }
    }

    // The matrix keeps its 27 rows; two of them need the integrity key and are left out of the system test
    public function test_matrix_has_27_tactics_and_25_without_the_key(): void
    {
        $this->assertCount(27, TamperMatrix::tactics());
        $withoutKey = TamperMatrix::withoutKeyHolder();
        $this->assertCount(25, $withoutKey);
        foreach (array_keys($withoutKey) as $tactic) {
            $this->assertStringStartsNotWith('insider_with_key_', $tactic);
        }
        $this->assertSame(2, TamperMatrix::minimumSteps('edit_finalized_route_skip_department'));
        $this->assertSame(1, TamperMatrix::minimumSteps('edit_title'));
    }

    // Editing one document flags that document and no other
    public function test_only_the_tampered_document_is_flagged(): void
    {
        $documents = $this->completedDocuments(3);
        $keyMark = $this->lastKeyHistoryId();

        TamperMatrix::apply('edit_title', $this->pdo(), $documents[1]['id']);

        $results = $this->audit();
        $this->assertSame([$documents[1]['id']], TamperDetection::flaggedDocuments($results));
        $this->assertSame([$documents[1]['id']], TamperDetection::expectedFlagged($documents[1]['id'], $keyMark));
    }

    // An audit of untouched documents flags nothing
    public function test_untouched_documents_flag_nothing(): void
    {
        $this->completedDocuments(3);

        $this->assertSame([], TamperDetection::flaggedDocuments($this->audit()));
    }

    // Replaced keys break the genuine entries the same accounts signed on other documents in that period
    public function test_rewriting_a_chain_flags_documents_of_the_same_signers(): void
    {
        $documents = $this->completedDocuments(3);
        $keyMark = $this->lastKeyHistoryId();

        TamperMatrix::apply('rewrite_whole_chain_with_attacker_keys', $this->pdo(), $documents[0]['id']);

        $everyDocument = array_column($documents, 'id');
        sort($everyDocument);
        $this->assertSame($everyDocument, TamperDetection::flaggedDocuments($this->audit()));
        $this->assertSame($everyDocument, TamperDetection::expectedFlagged($documents[0]['id'], $keyMark));
    }

    // A planted key that starts after every genuine entry changes no earlier entry
    public function test_a_key_planted_for_a_later_time_flags_no_other_document(): void
    {
        $documents = $this->completedDocuments(3);
        $keyMark = $this->lastKeyHistoryId();

        TamperMatrix::apply('append_log_signed_with_injected_attacker_key', $this->pdo(), $documents[1]['id']);

        $expected = [$documents[1]['id']];
        $this->assertSame($expected, TamperDetection::expectedFlagged($documents[1]['id'], $keyMark));
        $this->assertSame($expected, TamperDetection::flaggedDocuments($this->audit()));
    }

    // Past 1,000 failing entries the stored id list is cut: the full list is recomputed from the chains
    public function test_a_cut_entry_list_is_recomputed(): void
    {
        $documents = $this->completedDocuments(3);
        TamperMatrix::apply('rewrite_whole_chain_with_attacker_keys', $this->pdo(), $documents[0]['id']);
        $results = $this->audit();
        $this->assertGreaterThan(2, $results['total_mismatched_ids']);
        $withFullList = TamperDetection::flaggedDocuments($results);

        $results['mismatched_ids'] = array_slice($results['mismatched_ids'], 0, 2);

        $this->assertSame($withFullList, TamperDetection::flaggedDocuments($results));
    }

    // The log entry channel of one document is read from the recomputed list too, never from a cut one
    public function test_a_cut_entry_list_does_not_hide_the_log_entry_channel(): void
    {
        $document = $this->completedDocuments(1)[0];
        TamperMatrix::apply('edit_log_remarks', $this->pdo(), $document['id']);
        $results = $this->audit();
        $results['mismatched_ids'] = [];

        $this->assertContains('log_entry', TamperDetection::channels($results, $document['id'], $document['tracking_code']));
    }

    // Two keys activated at the same time: the newer row is the valid one, as in DigitalSignatureService::publicKeyAt()
    public function test_a_planted_key_that_ties_with_the_genuine_one_flags_its_signers_documents(): void
    {
        $documents = $this->completedDocuments(2);
        $keyMark = $this->lastKeyHistoryId();
        $plantedKey = $this->plantKey('cash.unit', '2000-01-01 00:00:00', null);

        $this->assertSame($plantedKey, DigitalSignatureService::publicKeyAt($this->fx['users']['cash.unit'], date('Y-m-d H:i:s')));
        $this->assertSame(array_column($documents, 'id'), TamperDetection::expectedFlagged($documents[0]['id'], $keyMark));
    }

    // A planted key that ended before the entries were signed is not the valid key of any of them
    public function test_a_planted_key_that_ended_earlier_flags_no_other_document(): void
    {
        $documents = $this->completedDocuments(2);
        $keyMark = $this->lastKeyHistoryId();
        $plantedKey = $this->plantKey('cash.unit', '2001-01-01 00:00:00', '2002-01-01 00:00:00');

        $this->assertNotSame($plantedKey, DigitalSignatureService::publicKeyAt($this->fx['users']['cash.unit'], date('Y-m-d H:i:s')));
        $this->assertSame([$documents[0]['id']], TamperDetection::expectedFlagged($documents[0]['id'], $keyMark));
    }

    // A recomputation that finds another count than the audit reported is never trusted
    public function test_a_cut_list_that_does_not_add_up_is_refused(): void
    {
        $documents = $this->completedDocuments(2);
        TamperMatrix::apply('edit_log_remarks', $this->pdo(), $documents[0]['id']);
        $results = $this->audit();
        $results['total_mismatched_ids']++;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage((string) $results['total_mismatched_ids']);
        TamperDetection::flaggedDocuments($results);
    }

    // Any other cut list could hide a flagged document, so it is refused with its name and both numbers
    public function test_any_other_cut_list_is_refused(): void
    {
        $this->completedDocuments(1);
        $lists = [
            'mismatched_document_tracking_codes' => 'live_state_errors_count',
            'invalid_entry_seal_ids' => 'invalid_entry_seals',
            'invalid_chain_seal_tracking_codes' => 'invalid_chain_seals',
        ];
        foreach ($lists as $list => $count) {
            $results = $this->audit();
            $results[$count] = 2;

            try {
                TamperDetection::flaggedDocuments($results);
                $this->fail("A cut {$list} was accepted");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($list, $exception->getMessage());
                $this->assertStringContainsString('2', $exception->getMessage());
            }
        }

        (new ChainCheckpointJob())->create();
        $results = $this->audit();
        $results['checkpoint']['missing_heads'] = 3;
        $this->expectExceptionMessage('missing_document_ids');
        TamperDetection::flaggedDocuments($results);
    }

    // A checkpoint file that is not intact belongs to no document, so it stops the check instead of passing
    public function test_a_checkpoint_file_that_is_not_intact_is_refused(): void
    {
        $this->completedDocuments(1);
        (new ChainCheckpointJob())->create();
        $results = $this->audit();
        $results['checkpoint']['file_intact'] = false;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('checkpoint');
        TamperDetection::flaggedDocuments($results);
    }

    // A deleted chain head is a flagged document
    public function test_a_missing_chain_head_flags_its_document(): void
    {
        $documents = $this->completedDocuments(2);
        (new ChainCheckpointJob())->create();
        TamperMatrix::apply('delete_tail_log_after_checkpoint', $this->pdo(), $documents[0]['id']);

        $this->assertSame([$documents[0]['id']], TamperDetection::flaggedDocuments($this->audit()));
    }

    // The freeze entry counts only when it is the newest entry, has no user and verifies with the system key
    public function test_the_system_freeze_entry_is_recognised_and_a_forged_one_is_not(): void
    {
        $documents = $this->completedDocuments(2);
        $this->assertFalse(TamperDetection::newestEntryIsSystemFreeze($documents[0]['id']));

        TamperMatrix::apply('edit_title', $this->pdo(), $documents[0]['id']);
        $this->assertTrue(TamperDetection::preAction($documents[0]['id'], $this->fx['users']['admin']));
        $this->assertTrue(TamperDetection::newestEntryIsSystemFreeze($documents[0]['id']));
        $this->assertFalse(TamperDetection::newestEntryIsSystemFreeze($documents[1]['id']));

        $db = Database::getInstance();
        $newestId = (int) $db->query('SELECT MAX(id) FROM document_logs WHERE document_id = :id', [':id' => $documents[0]['id']])->fetchColumn();
        $db->query('UPDATE document_logs SET remarks = :r WHERE id = :id', [':r' => 'edited', ':id' => $newestId]);
        $this->assertFalse(TamperDetection::newestEntryIsSystemFreeze($documents[0]['id']), 'A freeze entry whose text was edited no longer verifies.');
    }

    // The second step goes; a route with a single step has none to skip
    public function test_skip_department_removes_the_second_step(): void
    {
        $document = Fixtures::submit();
        $this->setRoute($document['id'], ['A', 'B', 'C']);
        Tamper::editFinalizedRouteSkipDepartment($this->pdo(), $document['id']);
        $this->assertSame(['A', 'C'], $this->route($document['id']));

        $this->setRoute($document['id'], ['A']);
        $this->expectException(RuntimeException::class);
        Tamper::editFinalizedRouteSkipDepartment($this->pdo(), $document['id']);
    }

    // Completed documents with the shared route, signed by the same accounts
    private function completedDocuments(int $count): array
    {
        $documents = [];
        for ($index = 0; $index < $count; $index++) {
            $document = Fixtures::submit();
            Fixtures::advanceTo($document['id'], 'completed', self::ROUTE);
            $documents[] = $document;
        }

        return $documents;
    }

    // One audit requested by the admin
    private function audit(): array
    {
        return IntegrityAudit::run($this->fx['users']['admin']);
    }

    // Add a new public key to a user's history for a period, and return it
    private function plantKey(string $username, string $activatedAt, ?string $deactivatedAt): string
    {
        $publicKey = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        Database::getInstance()->query(
            'INSERT INTO user_public_key_histories (user_id, public_key, activated_at, deactivated_at, created_at, updated_at) VALUES (:u, :k, :a, :d, NOW(), NOW())',
            [':u' => $this->fx['users'][$username], ':k' => $publicKey, ':a' => $activatedAt, ':d' => $deactivatedAt]
        );
        DigitalSignatureService::clearKeyCache();

        return $publicKey;
    }

    // Highest key history id, taken before a tactic plants keys
    private function lastKeyHistoryId(): int
    {
        return (int) Database::getInstance()->query('SELECT COALESCE(MAX(id), 0) FROM user_public_key_histories')->fetchColumn();
    }

    // Raw connection the tactics use
    private function pdo(): \PDO
    {
        return Database::getInstance()->getConnection();
    }

    // Store a route of department names, as a finalized route holds them
    private function setRoute(int $documentId, array $names): void
    {
        $steps = array_map(fn (string $name) => ['name' => $name], $names);
        Database::getInstance()->query('UPDATE documents SET finalized_route = :r WHERE id = :id', [':r' => json_encode($steps), ':id' => $documentId]);
    }

    // Department names of a document's finalized route
    private function route(int $documentId): array
    {
        $route = Database::getInstance()->query('SELECT finalized_route FROM documents WHERE id = :id', [':id' => $documentId])->fetchColumn();

        return array_column(json_decode($route, true), 'name');
    }
}
