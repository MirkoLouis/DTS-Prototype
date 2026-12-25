<?php

namespace App\Modules\Integrity;

use App\Common\Database\Database;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use App\Modules\System\QueueService;
use App\Modules\System\WorkerScheduleService;

/**
 * Starts the Integrity Check and finds the one that is running: the server owns it, so every page load (another tab,
 * the Back button, a restarted browser) attaches to the same check instead of starting a second one.
 */
class IntegrityCheckService
{
    // MySQL named lock held while looking for a running check and starting one, so two requests cannot both start one
    private const START_LOCK = 'dts_integrity_check_start';

    // The worker's daily check: its name in worker_schedule, its interval, and the wait before another try
    public const DAILY_TASK = 'integrity_check';
    private const DAILY_SECONDS = 86400;
    public const DAILY_RETRY_SECONDS = 300;

    // Statuses of a check whose job is still working ('finishing': writing its results)
    private const RUNNING = ['queued', 'processing', 'finishing'];

    /**
     * The queued or running check (id, status, progress, seconds since it was queued), or null when there is none.
     *
     * A check whose job is gone (the worker stopped and the job was recorded as abandoned) is marked failed, not waited for.
     */
    public static function active(): ?array
    {
        $db = Database::getInstance();
        $checks = $db->query("SELECT id, status, progress, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS elapsed_seconds FROM integrity_checks WHERE status IN ('queued', 'processing', 'finishing') ORDER BY created_at DESC")->fetchAll();
        foreach ($checks as $check) {
            if (self::hasJob((string) $check['id'])) {
                return [
                    'job_id' => (string) $check['id'],
                    'status' => (string) $check['status'],
                    'progress' => (int) $check['progress'],
                    'elapsed_seconds' => max(0, (int) $check['elapsed_seconds']),
                ];
            }
            $db->query("UPDATE integrity_checks SET status = 'failed', error_message = 'The check stopped before it finished (the worker was stopped or restarted). Run it again.', updated_at = NOW() WHERE id = :id AND status IN ('queued', 'processing', 'finishing')", [':id' => $check['id']]);
        }

        return null;
    }

    /**
     * Whether a check's results show no problem at all.
     *
     * Results written before a part existed have no entry for it; that part is then not counted.
     */
    public static function allVerified(array $results): bool
    {
        $counts = ['invalid_entry_seals', 'invalid_chain_seals', 'unsealed_entries', 'unsealed_documents', 'chain_seals_old_version', 'live_state_errors_count'];
        foreach ($counts as $count) {
            if (($results[$count] ?? 0) != 0) {
                return false;
            }
        }
        $checkpoint = $results['checkpoint'] ?? null;

        return $results['verified_percentage'] == 100
            && ($results['seal_configured'] ?? true)
            && ($checkpoint === null || ($checkpoint['missing_heads'] == 0 && $checkpoint['file_intact']))
            && ($results['audit_log']['bad_lines'] ?? []) === []
            && ($results['account_seals']['enforced'] ?? true)
            && ($results['account_seals']['accounts'] ?? []) === []
            && ($results['account_seals']['keys'] ?? []) === [];
    }

    /**
     * Start the daily check of the worker, when it is due.
     *
     * The day counts as done only once a check of its own is queued. While another check runs (its results go to whoever
     * asked for it, not to every administrator) or a cancelled one is still stopping, it is tried again after a few minutes.
     *
     * @return string|null what happened, for the worker's output, or null when the check is not due
     */
    public static function startDaily(WorkerScheduleService $schedule, int $now): ?string
    {
        if (!$schedule->isDue(self::DAILY_TASK, self::DAILY_SECONDS, $now)) {
            return null;
        }
        try {
            $started = !self::startOrAttach(null)['attached'];
            $outcome = $started ? 'Daily Integrity Check queued.' : 'Daily Integrity Check waits for the check that is running.';
        } catch (\Throwable $e) {
            $started = false;
            $outcome = 'Daily Integrity Check could not be queued: ' . $e->getMessage();
        }
        $schedule->markRun(self::DAILY_TASK, $started ? $now : $now - self::DAILY_SECONDS + self::DAILY_RETRY_SECONDS);

        return $outcome;
    }

    /**
     * Attach to the running check, or queue a new one; returns the check id and whether it was already running.
     *
     * @return array{job_id: string, attached: bool}
     */
    public static function startOrAttach(?int $userId): array
    {
        $db = Database::getInstance();
        if ((int) $db->query('SELECT GET_LOCK(:name, 10)', [':name' => self::START_LOCK])->fetchColumn() !== 1) {
            throw new \RuntimeException('Another request is starting the Integrity Check. Try again.');
        }
        try {
            $active = self::active();
            if ($active !== null) {
                return ['job_id' => $active['job_id'], 'attached' => true];
            }
            // A cancelled check stops at its next progress step; starting now would run two checks side by side
            if (self::cancelledStillStopping()) {
                throw new IntegrityCheckStoppingException('The cancelled Integrity Check is still stopping. Try again in a few seconds.');
            }

            $id = bin2hex(random_bytes(16));
            // One transaction: the worker never sees the job without its check row, nor a page the check without its job
            $connection = $db->getConnection();
            $connection->beginTransaction();
            try {
                $db->query("INSERT INTO integrity_checks (id, user_id, status, progress, created_at, updated_at) VALUES (:id, :user_id, 'queued', 0, NOW(), NOW())", [':id' => $id, ':user_id' => $userId]);
                (new QueueService())->dispatch(IntegrityCheckJob::class, [$id]);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                throw $e;
            }

            return ['job_id' => $id, 'attached' => false];
        } finally {
            $db->query('SELECT RELEASE_LOCK(:name)', [':name' => self::START_LOCK]);
        }
    }

    /**
     * Whether a cancelled check's job is still in the queue (it has not reached its next look for the cancel yet).
     */
    private static function cancelledStillStopping(): bool
    {
        $cancelled = Database::getInstance()->query("SELECT id FROM integrity_checks WHERE status = 'cancelled' AND updated_at > NOW() - INTERVAL 1 DAY")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($cancelled as $id) {
            if (self::hasJob((string) $id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the queue still holds the job of the given check (queued or running; the runner deletes it when done).
     */
    private static function hasJob(string $checkId): bool
    {
        return (bool) Database::getInstance()->query(
            "SELECT 1 FROM jobs WHERE JSON_UNQUOTE(JSON_EXTRACT(payload, '$.class')) = :class AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.data[0]')) = :id LIMIT 1",
            [':class' => IntegrityCheckJob::class, ':id' => $checkId]
        )->fetchColumn();
    }
}
