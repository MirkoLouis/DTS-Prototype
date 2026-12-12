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

    /**
     * Start without an audit log, checkpoints, check results or queued jobs.
     */
    protected function setUp(): void
    {
        parent::setUp();
        @unlink(SystemAuditService::path());
        @unlink(IntegrityCheckJob::sealablePath());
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
        $this->assertSame(403, $client->post('/system-health/seal-document/' . $stripped['tracking_code'], ['pin' => TestDatabase::PIN])['status']);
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
     * A review document is sealed on its own with the PIN, and the sealing is recorded with its source.
     */
    public function test_review_document_is_sealed_with_the_pin(): void
    {
        [, $stripped, ] = $this->checkWithBothGroups();
        $client = $this->admin();
        $url = '/system-health/seal-document/' . $stripped['tracking_code'];

        $client->post($url, ['pin' => '000000']);
        $client->get('/system-overview');
        $this->assertSame(0, $this->sealedEntries((int) $stripped['id']));

        $response = $client->post($url, ['pin' => TestDatabase::PIN]);
        $this->assertSame(302, $response['status']);
        $entries = (int) Database::getInstance()->query('SELECT COUNT(*) FROM document_logs WHERE document_id = :id', [':id' => $stripped['id']])->fetchColumn();
        $this->assertSame($entries, $this->sealedEntries((int) $stripped['id']));

        $entries = array_map(fn ($line) => json_decode($line, true), file(SystemAuditService::path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $written = array_values(array_filter($entries, fn ($entry) => $entry['event'] === 'chain_seals_written'));
        $this->assertCount(1, $written);
        $this->assertSame('system_overview_review', $written[0]['data']['source']);
        $this->assertSame($stripped['tracking_code'], $written[0]['data']['tracking_code']);
        $this->assertSame($this->fx['users']['admin'], $written[0]['data']['user_id']);
    }

    /**
     * A document whose chain does not verify is refused with the reason, even with the PIN.
     */
    public function test_refused_document_is_not_sealed(): void
    {
        $document = Fixtures::submit();
        $db = Database::getInstance();
        $db->query('UPDATE document_logs SET seal = NULL WHERE document_id = :id', [':id' => $document['id']]);
        $db->query('UPDATE documents SET chain_seal = NULL WHERE id = :id', [':id' => $document['id']]);
        $db->query("UPDATE documents SET title = 'edited' WHERE id = :id", [':id' => $document['id']]);
        $client = $this->admin();

        $client->post('/system-health/seal-document/' . $document['tracking_code'], ['pin' => TestDatabase::PIN]);

        $this->assertSame('', $this->chainSeal((int) $document['id']));
        $this->assertStringContainsString('was not sealed', $client->get('/system-overview')['body']);
    }

    /**
     * The overview shows the groups, the bulk form for the newest check, and a form per review document.
     */
    public function test_overview_shows_the_groups_and_forms(): void
    {
        [, $stripped, $checkId] = $this->checkWithBothGroups();

        $body = $this->admin()->get('/system-overview')['body'];

        $this->assertMatchesRegularExpression('/action="\/system-health\/seal-unsealed"[^>]*class="[^"]*sign-action/', $body);
        $this->assertStringContainsString('value="' . $checkId . '"', $body);
        $this->assertStringContainsString('Seal 1 document', $body);
        $this->assertStringContainsString('action="/system-health/seal-document/' . $stripped['tracking_code'] . '"', $body);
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
}
