<?php

namespace Tests\Http;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use App\Modules\Integrity\Jobs\SealUnsealedJob;
use App\Modules\System\SystemAuditService;
use Tests\Support\Fixtures;
use Tests\Support\HttpClient;
use Tests\Support\IntegrityAudit;
use Tests\Support\TestDatabase;
use Tests\TestCase;

/**
 * Sealing from System Overview: the bulk action queues a job for the newest check, and a review document is sealed on its own;
 * both are admin-only and need the Security PIN.
 */
class SealUnsealedTest extends TestCase
{
    private const BULK_URL = '/system-health/seal-unsealed';
    private const REVIEW_URL = '/system-health/seal-review';

    /**
     * Start without an audit log, checkpoints, check results or queued jobs.
     */
    protected function setUp(): void
    {
        parent::setUp();
        @unlink(SystemAuditService::path());
        @unlink(IntegrityCheckJob::sealablePath());
        @unlink(IntegrityCheckJob::reviewPath());
        @unlink(IntegrityCheckJob::resultPath());
        foreach (glob(ChainCheckpointJob::directory() . '/*') ?: [] as $file) {
            unlink($file);
        }
        Database::getInstance()->query('DELETE FROM jobs');
    }

    /**
     * On a sealed database: one old wholly unsealed document (sealable) and one with stripped entry seals (review).
     * Returns [sealable document, review document, check id].
     */
    private function checkWithBothGroups(): array
    {
        $db = Database::getInstance();
        $old = Fixtures::submit();
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id', [':id' => $old['id']]);
        $db->query('UPDATE documents SET chain_seal = NULL WHERE id = :id', [':id' => $old['id']]);
        sleep(1);
        SystemAuditService::record(ChainSealService::SEALED_EVENT, ['database' => (string) Config::get('database', 'dbname')]);
        $stripped = Fixtures::submit();
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id', [':id' => $stripped['id']]);

        $results = IntegrityAudit::run($this->fx['users']['admin']);

        return [$old, $stripped, $results['sealing']['check_id']];
    }

    /**
     * The payloads of the queued seal jobs.
     */
    private function queuedSealJobs(): array
    {
        $payloads = Database::getInstance()->query('SELECT payload FROM jobs')->fetchAll(\PDO::FETCH_COLUMN);
        $decoded = array_map(fn ($payload) => json_decode($payload, true), $payloads);

        return array_values(array_filter($decoded, fn ($job) => $job['class'] === SealUnsealedJob::class));
    }

    /**
     * The chain seal of a document, or an empty string.
     */
    private function chainSeal(int $documentId): string
    {
        return (string) Database::getInstance()->query('SELECT chain_seal FROM documents WHERE id = :id', [':id' => $documentId])->fetchColumn();
    }

    /**
     * How many entries of a document carry a seal.
     */
    private function sealedEntries(int $documentId): int
    {
        return (int) Database::getInstance()->query("SELECT COUNT(*) FROM document_logs WHERE document_id = :id AND seal IS NOT NULL AND seal <> ''", [':id' => $documentId])->fetchColumn();
    }

    /**
     * Sign in as the admin on System Overview so the CSRF token is current.
     */
    private function admin(): HttpClient
    {
        $client = HttpClient::start();
        $client->loginAs('admin');
        $client->get('/system-overview');

        return $client;
    }

    /**
     * Staff cannot use either action.
     */
    public function test_staff_cannot_seal(): void
    {
        [, $stripped, $checkId] = $this->checkWithBothGroups();
        $client = HttpClient::start();
        $client->loginAs('cash.unit');
        $client->get('/');

        $this->assertSame(403, $client->post(self::BULK_URL, ['check_id' => $checkId, 'pin' => TestDatabase::PIN])['status']);
        // The client takes the CSRF token from the last page, so load one between the posts
        $client->get('/');
        $this->assertSame(403, $client->post(self::REVIEW_URL, ['check_id' => $checkId, 'scope' => 'all', 'pin' => TestDatabase::PIN])['status']);
        $this->assertSame(403, $client->get('/api/system-health/review-documents?check_id=' . $checkId)['status']);
        $this->assertSame([], $this->queuedSealJobs());
        $this->assertSame(0, $this->sealedEntries((int) $stripped['id']));
    }

    /**
     * Without a PIN, or with a wrong one, nothing is queued.
     */
    public function test_bulk_seal_without_the_right_pin_queues_nothing(): void
    {
        [, , $checkId] = $this->checkWithBothGroups();
        $client = $this->admin();

        $response = $client->post(self::BULK_URL, ['check_id' => $checkId]);
        $this->assertSame(302, $response['status']);
        $this->assertSame('/system-overview', $response['headers']['location']);
        $client->get('/system-overview');
        $client->post(self::BULK_URL, ['check_id' => $checkId, 'pin' => '000000']);

        $this->assertSame([], $this->queuedSealJobs());
    }

    /**
     * A check id that is not the newest check's is refused.
     */
    public function test_bulk_seal_with_a_stale_check_is_refused(): void
    {
        [, , $checkId] = $this->checkWithBothGroups();
        $client = $this->admin();

        $client->post(self::BULK_URL, ['check_id' => 'not-' . $checkId, 'pin' => TestDatabase::PIN]);

        $this->assertSame([], $this->queuedSealJobs());
        $this->assertStringContainsString('The integrity check result is out of date. Run the Integrity Check again.', $client->get('/system-overview')['body']);
    }

    /**
     * The right PIN queues exactly one job carrying the check and the user, never the PIN.
     */
    public function test_bulk_seal_with_the_right_pin_queues_one_job(): void
    {
        [, , $checkId] = $this->checkWithBothGroups();
        $client = $this->admin();

        $client->post(self::BULK_URL, ['check_id' => $checkId, 'pin' => TestDatabase::PIN]);

        $jobs = $this->queuedSealJobs();
        $this->assertCount(1, $jobs);
        $this->assertSame([$checkId, $this->fx['users']['admin']], $jobs[0]['data']);
        $this->assertStringNotContainsString(TestDatabase::PIN, json_encode($jobs[0]));
        $this->assertStringContainsString('Sealing started.', $client->get('/system-overview')['body']);
    }

    /**
     * The overview shows the groups, the bulk form for the newest check, and a form per review document.
     */
    public function test_overview_shows_the_groups_and_forms(): void
    {
        [, , $checkId] = $this->checkWithBothGroups();

        $body = $this->admin()->get('/system-overview')['body'];

        $this->assertMatchesRegularExpression('/action="\/system-health\/seal-unsealed"[^>]*class="[^"]*sign-action/', $body);
        $this->assertStringContainsString('value="' . $checkId . '"', $body);
        $this->assertStringContainsString('Seal 1 document', $body);
        // Review documents are reached through the modal, not an inline list of forms
        $this->assertMatchesRegularExpression('/id="open-review-modal"[^>]*data-check-id="' . preg_quote($checkId, '/') . '"/', $body);
        $this->assertStringContainsString('Review 1 document', $body);
        $this->assertMatchesRegularExpression('/action="\/system-health\/seal-review"[^>]*class="[^"]*sign-action/', $body);
        $this->assertStringContainsString('id="review-modal"', $body);
        $this->assertStringContainsString('id="review-select-page"', $body);
        $this->assertStringNotContainsString('seal-document', $body);
    }

    /**
     * With nothing sealable there is no bulk form.
     */
    public function test_overview_has_no_bulk_form_when_nothing_is_sealable(): void
    {
        Fixtures::submit();
        IntegrityAudit::run($this->fx['users']['admin']);

        $body = $this->admin()->get('/system-overview')['body'];

        $this->assertStringNotContainsString('action="/system-health/seal-unsealed"', $body);
        $this->assertStringNotContainsString('id="open-review-modal"', $body);
    }

    /**
     * A check with nothing sealable queues no job.
     */
    public function test_bulk_seal_with_nothing_sealable_queues_nothing(): void
    {
        Fixtures::submit();
        $checkId = IntegrityAudit::run($this->fx['users']['admin'])['sealing']['check_id'];
        $client = $this->admin();

        $client->post(self::BULK_URL, ['check_id' => $checkId, 'pin' => TestDatabase::PIN]);

        $this->assertSame([], $this->queuedSealJobs());
        $this->assertStringContainsString('The newest Integrity Check found nothing to seal.', $client->get('/system-overview')['body']);
    }

    /**
     * Review documents come 25 to a page with their reasons; a stale check gets 409.
     */
    public function test_review_documents_are_paged(): void
    {
        $db = Database::getInstance();
        sleep(1);
        SystemAuditService::record(ChainSealService::SEALED_EVENT, ['database' => (string) Config::get('database', 'dbname')]);
        for ($i = 0; $i < 30; $i++) {
            $document = Fixtures::submit();
            $db->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id', [':id' => $document['id']]);
        }
        $checkId = IntegrityAudit::run($this->fx['users']['admin'])['sealing']['check_id'];
        $client = $this->admin();

        $first = json_decode($client->get('/api/system-health/review-documents?check_id=' . $checkId . '&page=1')['body'], true);
        $second = json_decode($client->get('/api/system-health/review-documents?check_id=' . $checkId . '&page=2')['body'], true);
        $beyond = json_decode($client->get('/api/system-health/review-documents?check_id=' . $checkId . '&page=99')['body'], true);

        $this->assertSame([30, 1, 25, 25], [$first['total'], $first['page'], $first['per_page'], count($first['documents'])]);
        $this->assertSame([2, 5], [$second['page'], count($second['documents'])]);
        $this->assertSame(2, $beyond['page']);
        $this->assertSame(['id', 'tracking_code', 'reason'], array_keys($first['documents'][0]));
        $this->assertSame('partly sealed: a seal may have been removed', $first['documents'][0]['reason']);
        $this->assertSame(409, $client->get('/api/system-health/review-documents?check_id=not-' . $checkId)['status']);
    }

    /**
     * Selected review documents are queued in one job; an id not on the check's review list is dropped.
     */
    public function test_seal_review_queues_selected_ids_and_drops_forged_ones(): void
    {
        [$old, $stripped, $checkId] = $this->checkWithBothGroups();
        $client = $this->admin();

        $client->post(self::REVIEW_URL, ['check_id' => $checkId, 'scope' => 'selected', 'document_ids' => $stripped['id'] . ',' . $old['id'] . ',999999', 'pin' => TestDatabase::PIN]);

        $jobs = $this->queuedSealJobs();
        $this->assertCount(1, $jobs);
        $this->assertSame([$checkId, $this->fx['users']['admin'], 'review', [(int) $stripped['id']]], $jobs[0]['data']);
        $this->assertStringNotContainsString(TestDatabase::PIN, json_encode($jobs[0]));
    }

    /**
     * "Select all" is resolved on the server from the check's full review list.
     */
    public function test_seal_review_all_queues_every_review_document(): void
    {
        [, $stripped, $checkId] = $this->checkWithBothGroups();
        $client = $this->admin();

        $client->post(self::REVIEW_URL, ['check_id' => $checkId, 'scope' => 'all', 'pin' => TestDatabase::PIN]);

        $this->assertSame([$checkId, $this->fx['users']['admin'], 'review', [(int) $stripped['id']]], $this->queuedSealJobs()[0]['data']);
    }

    /**
     * No PIN, an empty selection, or a stale check queues nothing.
     */
    public function test_seal_review_refusals_queue_nothing(): void
    {
        [, $stripped, $checkId] = $this->checkWithBothGroups();
        $client = $this->admin();

        $client->post(self::REVIEW_URL, ['check_id' => $checkId, 'scope' => 'selected', 'document_ids' => (string) $stripped['id']]);
        $client->get('/system-overview');
        $client->post(self::REVIEW_URL, ['check_id' => $checkId, 'scope' => 'selected', 'document_ids' => '999999', 'pin' => TestDatabase::PIN]);
        $this->assertStringContainsString('Select at least one document to seal.', $client->get('/system-overview')['body']);
        $client->post(self::REVIEW_URL, ['check_id' => 'not-' . $checkId, 'scope' => 'all', 'pin' => TestDatabase::PIN]);
        $this->assertStringContainsString('The integrity check result is out of date.', $client->get('/system-overview')['body']);

        $this->assertSame([], $this->queuedSealJobs());
    }

    /**
     * A large selection travels as one field, so PHP's max_input_vars (1000) cannot cut it or the PIN after it.
     */
    public function test_seal_review_accepts_a_selection_beyond_max_input_vars(): void
    {
        [, $stripped, $checkId] = $this->checkWithBothGroups();
        $client = $this->admin();
        $ids = array_merge(range(900000, 901499), [(int) $stripped['id']]);

        $client->post(self::REVIEW_URL, ['check_id' => $checkId, 'scope' => 'selected', 'document_ids' => implode(',', $ids), 'pin' => TestDatabase::PIN]);

        $jobs = $this->queuedSealJobs();
        $this->assertCount(1, $jobs);
        $this->assertSame([(int) $stripped['id']], $jobs[0]['data'][3]);
    }

    /**
     * Queued review documents leave the list and the count at once, so they cannot be queued a second time.
     */
    public function test_queued_review_documents_leave_the_list(): void
    {
        [, $stripped, $checkId] = $this->checkWithBothGroups();
        $client = $this->admin();

        $client->post(self::REVIEW_URL, ['check_id' => $checkId, 'scope' => 'selected', 'document_ids' => (string) $stripped['id'], 'pin' => TestDatabase::PIN]);
        $page = json_decode($client->get('/api/system-health/review-documents?check_id=' . $checkId)['body'], true);
        $this->assertSame(0, $page['total']);
        $this->assertSame([], $page['documents']);
        $this->assertStringNotContainsString('id="open-review-modal"', $client->get('/system-overview')['body']);

        $client->post(self::REVIEW_URL, ['check_id' => $checkId, 'scope' => 'selected', 'document_ids' => (string) $stripped['id'], 'pin' => TestDatabase::PIN]);
        $client->get('/system-overview');
        $client->post(self::REVIEW_URL, ['check_id' => $checkId, 'scope' => 'all', 'pin' => TestDatabase::PIN]);

        $this->assertCount(1, $this->queuedSealJobs());
    }

    /**
     * A queued bulk seal replaces the button with a running notice and cannot be queued a second time.
     */
    public function test_queued_bulk_seal_is_not_queued_twice(): void
    {
        [, , $checkId] = $this->checkWithBothGroups();
        $client = $this->admin();

        $client->post(self::BULK_URL, ['check_id' => $checkId, 'pin' => TestDatabase::PIN]);
        $body = $client->get('/system-overview')['body'];
        $this->assertStringNotContainsString('action="/system-health/seal-unsealed"', $body);
        $this->assertStringContainsString('Sealing 1 document in the background', $body);

        $client->post(self::BULK_URL, ['check_id' => $checkId, 'pin' => TestDatabase::PIN]);

        $this->assertCount(1, $this->queuedSealJobs());
        $this->assertStringContainsString('These documents are already being sealed.', $client->get('/system-overview')['body']);
    }

    /**
     * Seal rows of documents sealed since the check leave the issues table, and Freeze All leaves those documents alone.
     */
    public function test_issue_rows_sealed_since_the_check_are_dropped(): void
    {
        [$old, $stripped, $checkId] = $this->checkWithBothGroups();
        $link = fn (array $document) => '/documents/' . $document['tracking_code'] . '?back_to=system-overview';
        $client = $this->admin();
        $before = $client->get('/system-overview')['body'];
        $this->assertStringContainsString($link($old), $before);
        $this->assertStringContainsString($link($stripped), $before);

        ChainSealService::sealExisting(false, [(int) $old['id']], true, true);
        $after = $client->get('/system-overview')['body'];

        $this->assertStringNotContainsString($link($old), $after);
        $this->assertStringContainsString($link($stripped), $after);
        $this->assertMatchesRegularExpression('/[1-9]\d* issue row\(s\) sealed since this check/', $after);
        // The status keeps the check's numbers and says how many of them were sealed since
        $this->assertMatchesRegularExpression('#Chain seal mismatches</dt>(?:(?!</dd>).)*>1 sealed since the check#s', $after);
        $this->assertMatchesRegularExpression('#Invalid entry seals</dt>(?:(?!</dd>).)*>[1-9]\d* sealed since the check#s', $after);

        $client->post('/system-health/freeze-all', ['pin' => TestDatabase::PIN]);
        $status = fn (array $document) => Database::getInstance()->query('SELECT status FROM documents WHERE id = :id', [':id' => $document['id']])->fetchColumn();
        $this->assertNotSame('frozen', $status($old));
        $this->assertSame('frozen', $status($stripped));
    }
}
