<?php

namespace Tests\Http;

use App\Common\Database\Database;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use App\Modules\Integrity\SealableList;
use App\Modules\System\QueueService;
use Tests\Support\Fixtures;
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

    /**
     * A cancel that lands after the job's last look (here: right after it) still wins: the check stays cancelled and its
     * results never replace the newest check's.
     */
    public function test_cancel_after_the_last_poll_is_not_overwritten(): void
    {
        $db = Database::getInstance();
        // At least one document, so the job looks for the cancel at all
        Fixtures::submit();
        $db->query("INSERT INTO integrity_checks (id, status, progress, created_at, updated_at) VALUES ('late', 'queued', 0, NOW(), NOW())");
        @unlink(IntegrityCheckJob::resultPath());
        $job = new class ('late') extends IntegrityCheckJob {
            /** The admin cancels right after the job looked for the last time. */
            protected function cancelRequested(): bool
            {
                Database::getInstance()->query("UPDATE integrity_checks SET status = 'cancelled' WHERE id = 'late'");

                return false;
            }
        };

        $job->handle();

        $this->assertSame('cancelled', $db->query("SELECT status FROM integrity_checks WHERE id = 'late'")->fetchColumn());
        $this->assertFileDoesNotExist(IntegrityCheckJob::resultPath());
        $this->assertNull(SealableList::current('late'));
    }

    /**
     * While a cancelled check's job is still stopping, a new check is refused instead of running next to it.
     */
    public function test_start_is_refused_while_a_cancelled_check_stops(): void
    {
        $db = Database::getInstance();
        $db->query("INSERT INTO integrity_checks (id, status, progress, created_at, updated_at) VALUES ('stopping', 'cancelled', 40, NOW(), NOW())");
        (new QueueService())->dispatch(IntegrityCheckJob::class, ['stopping']);
        $client = $this->admin();

        $response = $client->post(self::RUN_URL, []);

        $this->assertSame(409, $response['status']);
        $this->assertStringContainsString('still stopping', json_decode($response['body'], true)['message']);
        $this->assertSame(1, $this->queuedCheckJobs());
    }
}
