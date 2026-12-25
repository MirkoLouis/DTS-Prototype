<?php

namespace Tests\Workflow;

use App\Modules\Integrity\SealableList;
use App\Modules\Integrity\ReviewList;
use App\Modules\Analytics\Jobs\GenerateReportJob;
use Tests\Support\SleepJob;
use App\Modules\Integrity\Jobs\SealUnsealedJob;
use App\Common\Database\Database;
use App\Modules\System\QueueService;
use Tests\TestCase;

/**
 * The job queue: one worker claims a job, and a job that stops sending its health ping is recorded.
 */
class QueueServiceTest extends TestCase
{
    private const NOW = 1_800_000_000;

    // Insert a queued job and return its id; reserved and heartbeat times are optional
    private function job(?int $reservedAt = null, ?int $heartbeatAt = null): int
    {
        $db = Database::getInstance();
        $db->query(
            "INSERT INTO jobs (queue, payload, attempts, reserved_at, heartbeat_at, available_at, created_at)
             VALUES ('default', :payload, 0, :reserved, :heartbeat, 0, 0)",
            [':payload' => json_encode(['class' => 'Example', 'data' => [1]]), ':reserved' => $reservedAt, ':heartbeat' => $heartbeatAt]
        );

        return (int) $db->getConnection()->lastInsertId();
    }

    // The row of a job, or false when it is no longer queued
    private function row(int $id): array|false
    {
        return Database::getInstance()->query('SELECT * FROM jobs WHERE id = :id', [':id' => $id])->fetch();
    }

    // Only the first claim of a job succeeds, and it starts the job's heartbeat clock
    public function test_a_job_is_claimed_once(): void
    {
        $id = $this->job();
        $queue = new QueueService();

        $this->assertTrue($queue->claim($id, self::NOW));
        $this->assertFalse($queue->claim($id, self::NOW + 1));

        $row = $this->row($id);
        $this->assertSame(1, (int) $row['attempts']);
        $this->assertSame(self::NOW, (int) $row['reserved_at']);
        $this->assertSame(self::NOW, (int) $row['heartbeat_at']);
    }

    // Number of failed-job records
    private function failedCount(): int
    {
        return (int) Database::getInstance()->query('SELECT COUNT(*) c FROM failed_jobs')->fetch()['c'];
    }

    // A reserved job whose health ping stopped more than the timeout ago is recorded and removed from the queue
    public function test_job_without_a_recent_heartbeat_is_recorded_as_abandoned(): void
    {
        $id = $this->job(self::NOW - 300, self::NOW - 61);

        $this->assertSame(1, (new QueueService())->recordAbandoned(self::NOW, 60));
        $this->assertFalse($this->row($id));

        // The record keeps the job's payload and says why, so an admin can decide what to do
        $failed = Database::getInstance()->query('SELECT queue, payload, exception FROM failed_jobs')->fetch();
        $this->assertSame('default', $failed['queue']);
        $this->assertSame(json_encode(['class' => 'Example', 'data' => [1]]), $failed['payload']);
        $this->assertStringContainsString('health ping', $failed['exception']);
        $this->assertStringContainsString('not retried', $failed['exception']);
    }

    // A job that keeps pinging is healthy however long it has been running
    public function test_job_with_a_fresh_heartbeat_is_left_alone_however_long_it_runs(): void
    {
        $id = $this->job(self::NOW - 7200, self::NOW - 5);

        $this->assertSame(0, (new QueueService())->recordAbandoned(self::NOW, 60));
        $this->assertNotFalse($this->row($id));
        $this->assertSame(0, $this->failedCount());
    }

    // A job nobody has claimed is not running, so it cannot be abandoned
    public function test_unreserved_job_is_left_alone(): void
    {
        $id = $this->job();

        $this->assertSame(0, (new QueueService())->recordAbandoned(self::NOW, 60));
        $this->assertNotFalse($this->row($id));
    }

    // A job that was claimed but whose runner never started pinging is recorded too
    public function test_claimed_job_whose_runner_never_started_is_recorded(): void
    {
        $id = $this->job();
        $queue = new QueueService();
        $queue->claim($id, self::NOW - 61);

        $this->assertSame(1, $queue->recordAbandoned(self::NOW, 60));
        $this->assertFalse($this->row($id));
    }

    // A ping moves the heartbeat forward for a reserved job and reports a missing job
    public function test_heartbeat_updates_a_reserved_job_and_reports_a_missing_one(): void
    {
        $id = $this->job(self::NOW - 30, self::NOW - 30);
        $queue = new QueueService();

        $this->assertTrue($queue->heartbeat($id, self::NOW));
        $this->assertSame(self::NOW, (int) $this->row($id)['heartbeat_at']);

        // The same second again still counts as alive; a deleted job does not
        $this->assertTrue($queue->heartbeat($id, self::NOW));
        Database::getInstance()->query('DELETE FROM jobs WHERE id = :id', [':id' => $id]);
        $this->assertFalse($queue->heartbeat($id, self::NOW + 10));
    }

    // A finished job leaves the queue without a failure record
    public function test_finished_job_is_removed_from_the_queue(): void
    {
        $id = $this->job(self::NOW, self::NOW);

        $this->assertTrue((new QueueService())->finish($id));
        $this->assertFalse($this->row($id));
        $this->assertSame(0, $this->failedCount());
    }

    // A failed job is recorded once with its error and leaves the queue
    public function test_failed_job_is_recorded_once(): void
    {
        $id = $this->job(self::NOW, self::NOW);

        $this->assertTrue((new QueueService())->fail($id, 'Disk is full.'));
        $this->assertFalse($this->row($id));
        $failed = Database::getInstance()->query('SELECT payload, exception FROM failed_jobs')->fetchAll();
        $this->assertCount(1, $failed);
        $this->assertSame('Disk is full.', $failed[0]['exception']);
        $this->assertSame(json_encode(['class' => 'Example', 'data' => [1]]), $failed[0]['payload']);
    }

    // A job already recorded as abandoned is not recorded a second time when its runner fails later
    public function test_job_already_recorded_as_abandoned_is_not_recorded_twice(): void
    {
        $id = $this->job(self::NOW - 300, self::NOW - 61);
        $queue = new QueueService();
        $queue->recordAbandoned(self::NOW, 60);

        $this->assertFalse($queue->fail($id, 'Failed after it was recorded.'));
        $this->assertFalse($queue->finish($id));
        $this->assertSame(1, $this->failedCount());
    }

    // The abandoned timeout is never shorter than three pings, whatever the configuration says
    public function test_abandoned_timeout_is_at_least_three_pings(): void
    {
        $this->assertSame(60, QueueService::abandonedTimeout(60, 10));
        $this->assertSame(30, QueueService::abandonedTimeout(0, 10));
        $this->assertSame(30, QueueService::abandonedTimeout(5, 10));
        $this->assertSame(3, QueueService::abandonedTimeout(0, 0));
    }

    // dispatch() queues a due, unreserved job in the payload format runner.php reads, and returns its id
    public function test_dispatch_queues_a_due_job_in_the_runner_format(): void
    {
        $queue = new QueueService();

        $id = $queue->dispatch(SleepJob::class, [3, false]);

        $job = Database::getInstance()->query('SELECT * FROM jobs WHERE id = :id', [':id' => $id])->fetch();
        $this->assertSame('default', $job['queue']);
        $payload = json_decode($job['payload'], true);
        $this->assertSame([SleepJob::class, [3, false]], [$payload['class'], $payload['data']]);
        $this->assertInstanceOf(SleepJob::class, $queue->openJob($job));
        $this->assertNull($job['reserved_at']);
        $this->assertSame(0, (int) $job['attempts']);
        $this->assertSame($id, (int) $queue->nextPending()['id']);
    }

    // A job class that does not exist is refused when queued, not discovered later by the worker
    public function test_dispatch_refuses_an_unknown_class(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new QueueService())->dispatch('App\\NoSuchJob');
    }

    // A class of the application that is not a job is refused too
    public function test_dispatch_refuses_a_class_that_is_not_a_job(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new QueueService())->dispatch(QueueService::class);
    }

    // The message openJob() refuses a payload with
    private function refusal(array $payload): string
    {
        try {
            (new QueueService())->openJob(['payload' => json_encode($payload)]);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        $this->fail('The job was accepted.');
    }

    // The payload of a job queued by the application
    private function queuedPayload(): array
    {
        $id = (new QueueService())->dispatch(SleepJob::class, [0]);

        return json_decode(Database::getInstance()->query('SELECT payload FROM jobs WHERE id = :id', [':id' => $id])->fetchColumn(), true);
    }

    // A row written straight into the jobs table, or a queued job whose class or arguments were edited, never runs
    public function test_an_unsigned_or_edited_job_is_refused(): void
    {
        $payload = $this->queuedPayload();

        $this->assertStringContainsString('signature', $this->refusal(['class' => SleepJob::class, 'data' => [0]]));
        $this->assertStringContainsString('signature', $this->refusal(['data' => [5]] + $payload));
        $this->assertStringContainsString('signature', $this->refusal(['class' => SealUnsealedJob::class] + $payload));
        $this->assertStringContainsString('signature', $this->refusal(['queued_at' => time() + 60] + $payload));
    }

    // A copy of a job that has run is refused, although its signature verifies
    public function test_a_job_runs_only_once(): void
    {
        $payload = $this->queuedPayload();

        $this->assertInstanceOf(SleepJob::class, (new QueueService())->openJob(['payload' => json_encode($payload)]));
        $this->assertStringContainsString('already run', $this->refusal($payload));
    }

    // A signed job kept back for more than a day is refused
    public function test_an_old_job_is_refused(): void
    {
        $job = ['class' => SleepJob::class, 'data' => [0], 'queued_at' => time() - QueueService::MAX_JOB_AGE_SECONDS - 1, 'nonce' => 'old'];
        $job['mac'] = (new \ReflectionMethod(QueueService::class, 'jobMac'))->invoke(null, $job);

        $this->assertStringContainsString('more than a day', $this->refusal($job));
    }

    // Queue a job, make it too old, and let the queue refuse it
    private function refuseAsExpired(string $class, array $data): void
    {
        $job = ['class' => $class, 'data' => $data, 'queued_at' => time() - QueueService::MAX_JOB_AGE_SECONDS - 1, 'nonce' => bin2hex(random_bytes(8))];
        $job['mac'] = (new \ReflectionMethod(QueueService::class, 'jobMac'))->invoke(null, $job);
        $this->assertStringContainsString('more than a day', $this->refusal($job));
    }

    // A report its owner cancelled stays cancelled when its job expires, without a notification
    public function test_an_expired_cancelled_report_stays_cancelled(): void
    {
        $db = Database::getInstance();
        $user = $this->fx['users']['records.unit'];
        $db->query("INSERT INTO report_jobs (id, user_id, status) VALUES ('report-3', :u, 'cancelled')", [':u' => $user]);

        $this->refuseAsExpired(GenerateReportJob::class, ['report-3', $user, []]);

        $this->assertSame('cancelled', $db->query("SELECT status FROM report_jobs WHERE id = 'report-3'")->fetchColumn());
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM notifications WHERE user_id = :u', [':u' => $user])->fetchColumn());
    }

    // An expired report is marked failed and its requester is told, so the page stops waiting
    public function test_an_expired_report_is_marked_failed(): void
    {
        $db = Database::getInstance();
        $user = $this->fx['users']['records.unit'];
        $db->query("INSERT INTO report_jobs (id, user_id, status) VALUES ('report-1', :u, 'queued')", [':u' => $user]);

        $this->refuseAsExpired(GenerateReportJob::class, ['report-1', $user, []]);

        $this->assertSame('failed', $db->query("SELECT status FROM report_jobs WHERE id = 'report-1'")->fetchColumn());
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM notifications WHERE user_id = :u', [':u' => $user])->fetchColumn());
    }

    // Expired sealing jobs give their documents back to the lists
    public function test_expired_sealing_jobs_release_their_documents(): void
    {
        $admin = $this->fx['users']['admin'];
        SealableList::write('check-1', [5], []);
        SealableList::queue('check-1');
        ReviewList::write('check-1', [[7, 'DEPED-7', 'reason']]);
        ReviewList::markPending('check-1', [7]);

        $this->refuseAsExpired(SealUnsealedJob::class, ['check-1', $admin]);
        $this->refuseAsExpired(SealUnsealedJob::class, ['check-1', $admin, SealUnsealedJob::MODE_REVIEW, [7]]);

        $this->assertFalse(SealableList::current('check-1')['queued']);
        $this->assertCount(1, ReviewList::visible('check-1'));
    }

    // A forged row never reaches the job, not even its expiry
    public function test_an_unsigned_expired_job_changes_nothing(): void
    {
        $db = Database::getInstance();
        $user = $this->fx['users']['records.unit'];
        $db->query("INSERT INTO report_jobs (id, user_id, status) VALUES ('report-2', :u, 'queued')", [':u' => $user]);

        $this->refusal(['class' => GenerateReportJob::class, 'data' => ['report-2', $user, []], 'queued_at' => 1, 'nonce' => 'x', 'mac' => str_repeat('0', 64)]);

        $this->assertSame('queued', $db->query("SELECT status FROM report_jobs WHERE id = 'report-2'")->fetchColumn());
    }
}
