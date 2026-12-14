<?php

namespace Tests\Http;

use App\Common\Database\Database;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use Tests\Support\HttpClient;
use Tests\TestCase;

/**
 * The server owns the running Integrity Check: one at a time, and every page load can find it again.
 */
class IntegrityCheckRunTest extends TestCase
{
    private const RUN_URL = '/system-health/run-check';
    private const ACTIVE_URL = '/api/system-health/integrity-active';

    /**
     * Start without queued jobs or checks.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Database::getInstance()->query('DELETE FROM jobs');
        Database::getInstance()->query('DELETE FROM integrity_checks');
    }

    /**
     * An admin client on System Overview (so the next POST has a CSRF token).
     */
    private function admin(): HttpClient
    {
        $client = HttpClient::start();
        $client->loginAs('admin');
        $client->get('/system-overview');

        return $client;
    }

    /**
     * Start a check and return the decoded answer; loads a page afterwards so the next POST has a token again.
     */
    private function startCheck(HttpClient $client): array
    {
        $response = $client->post(self::RUN_URL, []);
        $this->assertSame(200, $response['status'], $response['body']);
        $client->get('/system-overview');

        return json_decode($response['body'], true);
    }

    /**
     * The number of queued integrity check jobs.
     */
    private function queuedCheckJobs(): int
    {
        $payloads = Database::getInstance()->query('SELECT payload FROM jobs')->fetchAll(\PDO::FETCH_COLUMN);

        return count(array_filter($payloads, fn ($payload) => json_decode($payload, true)['class'] === IntegrityCheckJob::class));
    }

    /**
     * Starting a check while one is queued or running attaches to it instead of queuing a second one.
     */
    public function test_starting_while_a_check_runs_attaches_to_it(): void
    {
        $client = $this->admin();

        $first = $this->startCheck($client);
        $second = $this->startCheck($client);

        $this->assertFalse($first['attached']);
        $this->assertTrue($second['attached']);
        $this->assertSame($first['job_id'], $second['job_id']);
        $this->assertSame(1, $this->queuedCheckJobs());
    }

    /**
     * Any page load can ask for the running check, with its progress and how long it has run (server time).
     */
    public function test_active_check_is_reported(): void
    {
        $client = $this->admin();
        $this->assertNull(json_decode($client->get(self::ACTIVE_URL)['body'], true)['job_id']);
        $client->get('/system-overview');

        $jobId = $this->startCheck($client)['job_id'];
        $active = json_decode($client->get(self::ACTIVE_URL)['body'], true);

        $this->assertSame($jobId, $active['job_id']);
        $this->assertSame('queued', $active['status']);
        $this->assertSame(0, $active['progress']);
        $this->assertGreaterThanOrEqual(0, $active['elapsed_seconds']);
    }

    /**
     * A check whose job is gone (worker stopped, job recorded as abandoned) is not waited for: it is marked failed.
     */
    public function test_check_without_its_job_is_marked_failed(): void
    {
        $db = Database::getInstance();
        $db->query("INSERT INTO integrity_checks (id, status, progress, created_at, updated_at) VALUES ('orphan', 'processing', 40, NOW(), NOW())");
        $client = $this->admin();

        $this->assertNull(json_decode($client->get(self::ACTIVE_URL)['body'], true)['job_id']);
        $orphan = $db->query("SELECT status, error_message FROM integrity_checks WHERE id = 'orphan'")->fetch();
        $this->assertSame('failed', $orphan['status']);
        $this->assertStringContainsString('stopped before it finished', $orphan['error_message']);
        $client->get('/system-overview');

        $this->assertFalse($this->startCheck($client)['attached']);
    }

    /**
     * Once the check has finished, the next request starts a new one.
     */
    public function test_finished_check_lets_a_new_one_start(): void
    {
        $client = $this->admin();
        $first = $this->startCheck($client)['job_id'];
        Database::getInstance()->query("UPDATE integrity_checks SET status = 'completed', progress = 100 WHERE id = :id", [':id' => $first]);
        Database::getInstance()->query('DELETE FROM jobs');

        $second = $this->startCheck($client);

        $this->assertFalse($second['attached']);
        $this->assertNotSame($first, $second['job_id']);
    }

    /**
     * A cancelled check stays cancelled (the job's stop is not recorded as a failure).
     */
    public function test_cancelled_check_stays_cancelled(): void
    {
        $db = Database::getInstance();
        $db->query("INSERT INTO integrity_checks (id, status, progress, created_at, updated_at) VALUES ('stopped', 'cancelled', 0, NOW(), NOW())");

        (new IntegrityCheckJob('stopped'))->handle();

        $this->assertSame('cancelled', $db->query("SELECT status FROM integrity_checks WHERE id = 'stopped'")->fetchColumn());
    }
}
