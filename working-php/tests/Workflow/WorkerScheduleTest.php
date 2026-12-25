<?php

namespace Tests\Workflow;

use App\Modules\Integrity\IntegrityCheckService;
use App\Common\Database\Database;
use App\Modules\System\WorkerScheduleService;
use Tests\TestCase;

class WorkerScheduleTest extends TestCase
{
    private const DAY = 86400;
    private const T0 = 1_800_000_000;

    // A task that has never run is due immediately
    public function test_never_run_task_is_due(): void
    {
        $this->assertTrue((new WorkerScheduleService())->isDue('checkpoint', self::DAY, self::T0));
    }

    // A task is not due before its interval has passed, and is due once it has
    public function test_task_is_due_only_after_its_interval(): void
    {
        $schedule = new WorkerScheduleService();
        $schedule->markRun('checkpoint', self::T0);

        // One second short of the interval, then exactly the interval
        $this->assertFalse($schedule->isDue('checkpoint', self::DAY, self::T0 + self::DAY - 1));
        $this->assertTrue($schedule->isDue('checkpoint', self::DAY, self::T0 + self::DAY));
    }

    // A worker restart (a new process, so a new service instance) does not push a daily task back
    public function test_restart_does_not_postpone_daily_task(): void
    {
        // The task ran, then the worker restarted 23 hours later
        (new WorkerScheduleService())->markRun('checkpoint', self::T0);
        $afterRestart = new WorkerScheduleService();

        // Not yet due at 23 h, due at 24 h, counted from the run before the restart
        $this->assertFalse($afterRestart->isDue('checkpoint', self::DAY, self::T0 + 23 * 3600));
        $this->assertTrue($afterRestart->isDue('checkpoint', self::DAY, self::T0 + self::DAY));
    }

    // After a long outage a task runs once, not once per missed interval
    public function test_task_runs_once_after_downtime(): void
    {
        $schedule = new WorkerScheduleService();
        $schedule->markRun('checkpoint', self::T0);

        // Three days down: due, runs, and is then not due again until a day later
        $now = self::T0 + 3 * self::DAY;
        $this->assertTrue($schedule->isDue('checkpoint', self::DAY, $now));
        $schedule->markRun('checkpoint', $now);
        $this->assertFalse($schedule->isDue('checkpoint', self::DAY, $now + 1));
    }

    // Tasks are scheduled independently of each other
    public function test_tasks_are_independent(): void
    {
        $schedule = new WorkerScheduleService();
        $schedule->markRun('checkpoint', self::T0);

        $this->assertTrue($schedule->isDue('db_metrics_sample', 300, self::T0));
        $this->assertSame(self::T0, $schedule->lastRun('checkpoint'));
        $this->assertNull($schedule->lastRun('db_metrics_sample'));
    }

    // A last run in the future (clock corrected, or the row edited) does not hold a task back
    public function test_a_last_run_in_the_future_is_due(): void
    {
        $schedule = new WorkerScheduleService();
        $schedule->markRun('integrity_check', self::T0 + 10 * self::DAY);

        $this->assertTrue($schedule->isDue('integrity_check', self::DAY, self::T0));
    }

    // The daily check counts as done only once a check of its own is queued; until then it is tried again after a few minutes
    public function test_the_daily_check_waits_for_a_running_check(): void
    {
        $schedule = new WorkerScheduleService();
        $manual = IntegrityCheckService::startOrAttach($this->fx['users']['admin'])['job_id'];

        $this->assertStringContainsString('waits', (string) IntegrityCheckService::startDaily($schedule, self::T0));
        $this->assertNull(IntegrityCheckService::startDaily($schedule, self::T0 + IntegrityCheckService::DAILY_RETRY_SECONDS - 1));

        // Cancelled but still in the queue: refused, and tried again as well
        $db = Database::getInstance();
        $db->query("UPDATE integrity_checks SET status = 'cancelled', updated_at = NOW() WHERE id = :id", [':id' => $manual]);
        $retry = self::T0 + IntegrityCheckService::DAILY_RETRY_SECONDS;
        $this->assertStringContainsString('could not be queued', (string) IntegrityCheckService::startDaily($schedule, $retry));

        $db->query('DELETE FROM jobs');
        $retry += IntegrityCheckService::DAILY_RETRY_SECONDS;
        $this->assertStringContainsString('queued.', (string) IntegrityCheckService::startDaily($schedule, $retry));
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM integrity_checks WHERE user_id IS NULL')->fetchColumn());
        $this->assertNull(IntegrityCheckService::startDaily($schedule, $retry + self::DAY - 1));
    }
}
