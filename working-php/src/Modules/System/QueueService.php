<?php

namespace App\Modules\System;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Common\Security\IntegrityKey;
use App\Modules\Analytics\Jobs\GenerateReportJob;
use App\Modules\Integrity\Jobs\IntegrityCheckJob;
use App\Modules\Integrity\Jobs\SealUnsealedJob;
use App\Modules\System\Jobs\CreateBackupJob;
use App\Modules\System\Jobs\RestoreBackupJob;

/**
 * The database job queue (jobs table): claiming a job and tracking whether a running job is alive.
 *
 * Used by the worker (console.php), the job runner (runner.php) and the heartbeat helper
 * (scripts/job-heartbeat.php).
 *
 * A job row is signed with APP_INTEGRITY_KEY when it is queued and checked before it runs, so a row written straight
 * into the jobs table never runs. See documentation/CHAIN_SEAL.md, "Queued jobs are signed".
 */
class QueueService
{
    // The next due, unreserved job. Oldest availability first, then id; the order matches the index
    // jobs(reserved_at, available_at), whose entries end in the id, so MySQL reads one row and does not sort
    public const NEXT_PENDING_SQL = "SELECT * FROM jobs WHERE reserved_at IS NULL AND available_at <= UNIX_TIMESTAMP() ORDER BY available_at ASC, id ASC LIMIT 1";

    // The only classes a job may name
    private const JOB_CLASSES = [
        CreateBackupJob::class,
        RestoreBackupJob::class,
        IntegrityCheckJob::class,
        SealUnsealedJob::class,
        GenerateReportJob::class,
    ];

    // A job that has not started this many seconds after it was queued is refused
    public const MAX_JOB_AGE_SECONDS = 86400;
    public const EXPIRED_MESSAGE = 'it was queued more than a day ago. Start it again if it is still needed.';

    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    /**
     * Queue a job for the worker, due now, in the payload format runner.php reads; returns the job id.
     *
     * @param class-string $jobClass a class with a handle() method; its constructor receives $data as arguments
     * @param array $data constructor arguments, stored as JSON (never put secrets such as a PIN here)
     * @throws \InvalidArgumentException when the class is not a known job
     * @throws \App\Common\Security\IntegrityKeyMissingException when there is no key to sign the job with
     */
    public function dispatch(string $jobClass, array $data = []): int
    {
        if (!self::isJobClass($jobClass)) {
            throw new \InvalidArgumentException("{$jobClass} is not a known job class.");
        }
        $job = ['class' => $jobClass, 'data' => array_values($data), 'queued_at' => time(), 'nonce' => bin2hex(random_bytes(16))];
        $this->db->query(
            "INSERT INTO jobs (queue, payload, attempts, available_at, created_at) VALUES ('default', :payload, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())",
            [':payload' => json_encode($job + ['mac' => self::jobMac($job)])]
        );

        return (int) $this->db->getConnection()->lastInsertId();
    }

    /**
     * Check a claimed job's signature, age and single use, and return the job object to run.
     *
     * The nonce is remembered in a file outside the database, so a copied row cannot run a job a second time. A job that is
     * too old does not run either, but its expire() method (when it has one) tells the requester and frees what waits for it.
     *
     * @param array $row the row of the jobs table
     * @throws \RuntimeException when the job was not queued by the application, is too old or has already run
     */
    public function openJob(array $row): object
    {
        $job = json_decode((string) $row['payload'], true);
        if (!is_array($job) || !is_string($job['mac'] ?? null) || !hash_equals(self::jobMac($job), $job['mac'])) {
            throw new \RuntimeException('Job refused: its signature does not verify, so the application did not queue it (or it was queued before version 2.7.26).');
        }
        if (!self::isJobClass($job['class'])) {
            throw new \RuntimeException("Job refused: {$job['class']} is not a known job class.");
        }
        self::useNonce($job['nonce']);
        $instance = new $job['class'](...$job['data']);
        if (time() - $job['queued_at'] > self::MAX_JOB_AGE_SECONDS) {
            if (method_exists($instance, 'expire')) {
                $instance->expire(self::EXPIRED_MESSAGE);
            }
            throw new \RuntimeException('Job refused: ' . self::EXPIRED_MESSAGE);
        }

        return $instance;
    }

    /**
     * Whether a class may run as a job (the test suite may also queue its own job classes).
     */
    private static function isJobClass(string $class): bool
    {
        return in_array($class, self::JOB_CLASSES, true)
            || (Config::isTesting() && str_starts_with($class, 'Tests\\Support\\') && class_exists($class));
    }

    /**
     * The signature of a job: HMAC over its class, arguments, queue time and nonce.
     */
    private static function jobMac(array $job): string
    {
        return IntegrityKey::hmac(json_encode(
            ['queued-job-v1', $job['class'] ?? null, $job['data'] ?? null, $job['queued_at'] ?? null, $job['nonce'] ?? null],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));
    }

    /**
     * Folder with one empty file per job that has started; the test suite keeps its own.
     */
    private static function usedNonceDirectory(): string
    {
        return Config::isTesting() ? Config::testPath('logs/used-jobs') : BASE_PATH . '/storage/logs/used-jobs';
    }

    /**
     * Mark a nonce as used, once: mode 'x' creates the file and fails when it is already there.
     */
    private static function useNonce(string $nonce): void
    {
        $directory = self::usedNonceDirectory();
        if (!is_dir($directory)) {
            @mkdir($directory, 0770, true);
        }

        // Older nonces belong to jobs the age limit already refuses
        foreach (glob($directory . '/*.log') ?: [] as $file) {
            if (time() - (int) @filemtime($file) > 2 * self::MAX_JOB_AGE_SECONDS) {
                @unlink($file);
            }
        }

        $path = $directory . '/' . $nonce . '.log';
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new \RuntimeException(is_file($path) ? 'Job refused: it has already run.' : "Job refused: {$directory} is not writable, so its single use cannot be recorded.");
        }
        fclose($handle);
    }

    /**
     * The next job a worker should try to claim, or null when none is due.
     */
    public function nextPending(): ?array
    {
        // Read-only lookup; claim() decides which worker actually gets the job
        $job = $this->db->query(self::NEXT_PENDING_SQL)->fetch();
        return $job === false ? null : $job;
    }

    /**
     * Reserve a queued job for this worker.
     *
     * The UPDATE only matches an unreserved row, so when several workers race for the same job
     * exactly one of them changes it. Claiming also starts the job's heartbeat clock.
     *
     * @return bool true for the one worker whose UPDATE reserved the job
     */
    public function claim(int $jobId, int $now): bool
    {
        $claim = $this->db->query(
            "UPDATE jobs SET reserved_at = :reserved, heartbeat_at = :heartbeat, attempts = attempts + 1 WHERE id = :id AND reserved_at IS NULL",
            [':reserved' => $now, ':heartbeat' => $now, ':id' => $jobId]
        );

        return $claim->rowCount() === 1;
    }

    /**
     * Record that a running job is alive.
     *
     * @return bool false when the job is no longer reserved in the queue (finished, failed or recorded as abandoned)
     */
    public function heartbeat(int $jobId, int $now): bool
    {
        $ping = $this->db->query(
            "UPDATE jobs SET heartbeat_at = :now WHERE id = :id AND reserved_at IS NOT NULL",
            [':now' => $now, ':id' => $jobId]
        );
        if ($ping->rowCount() === 1) {
            return true;
        }

        // No row changed: either the time is the same second as the last ping, or the job is gone
        return (bool) $this->db->query("SELECT 1 FROM jobs WHERE id = :id AND reserved_at IS NOT NULL", [':id' => $jobId])->fetch();
    }

    /**
     * Record every reserved job whose health ping has stopped, and remove it from the queue.
     *
     * Such a job's process ended without finishing (it crashed, was killed, or the server restarted).
     * It is written to failed_jobs so an admin sees it, and it is never run again automatically:
     * repeating a backup or a restore that nobody asked for again is unsafe.
     *
     * @return int number of jobs recorded
     */
    public function recordAbandoned(int $now, int $timeoutSeconds): int
    {
        // A job that was claimed but never pinged is measured from its claim
        $abandoned = $this->db->query(
            "SELECT * FROM jobs WHERE reserved_at IS NOT NULL AND COALESCE(heartbeat_at, reserved_at) < :cutoff",
            [':cutoff' => $now - $timeoutSeconds]
        )->fetchAll();

        // Each job is removed and recorded together; one that finished in the meantime is skipped
        $reason = "Job stopped sending its health ping for more than {$timeoutSeconds} seconds (its process ended or the server restarted); recorded here and not retried.";
        $recorded = 0;
        foreach ($abandoned as $job) {
            if ($this->fail((int) $job['id'], $reason)) {
                $recorded++;
            }
        }

        return $recorded;
    }

    /**
     * Remove a job that finished successfully from the queue.
     *
     * @return bool false when the job was no longer queued (it had already been recorded as abandoned)
     */
    public function finish(int $jobId): bool
    {
        return $this->db->query("DELETE FROM jobs WHERE id = :id", [':id' => $jobId])->rowCount() === 1;
    }

    /**
     * Record a job under failed jobs and remove it from the queue, as one step.
     *
     * The record is written only when this call removed the job, so a job is never recorded twice
     * (for example once as abandoned and again when its runner fails later).
     *
     * @param string $reason the error text shown to the admin
     * @return bool true when the job was removed and recorded by this call
     */
    public function fail(int $jobId, string $reason): bool
    {
        $connection = $this->db->getConnection();
        $connection->beginTransaction();
        try {
            // Lock and read the job, so its queue and payload go into the record
            $job = $this->db->query("SELECT queue, payload FROM jobs WHERE id = :id FOR UPDATE", [':id' => $jobId])->fetch();
            if (!$job) {
                $connection->rollBack();
                return false;
            }

            $this->db->query("DELETE FROM jobs WHERE id = :id", [':id' => $jobId]);
            $this->db->query(
                "INSERT INTO failed_jobs (uuid, connection, queue, payload, exception, failed_at) VALUES (:uuid, 'database', :queue, :payload, :exception, NOW())",
                [':uuid' => bin2hex(random_bytes(16)), ':queue' => $job['queue'], ':payload' => $job['payload'], ':exception' => $reason]
            );
            $connection->commit();

            return true;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Seconds without a ping after which a job counts as abandoned.
     *
     * Never shorter than three ping intervals, so a missing or zero setting cannot make every
     * running job look abandoned.
     */
    public static function abandonedTimeout(int $configuredSeconds, int $heartbeatSeconds): int
    {
        return max($configuredSeconds, 3 * max(1, $heartbeatSeconds));
    }

    /**
     * Start the helper process that pings for a running job.
     *
     * The job itself runs in one PHP process that cannot ping while it is inside a long call (a database
     * dump, one large query), so a separate small process does it. No shell is involved.
     *
     * @param int|null $intervalSeconds seconds between pings; null uses JOB_HEARTBEAT_SECONDS
     * @return resource the process handle, for stopHeartbeat()
     */
    public function startHeartbeat(int $jobId, int $runnerPid, ?int $intervalSeconds = null)
    {
        $command = [PHP_BINARY, BASE_PATH . '/scripts/job-heartbeat.php', (string) $jobId, (string) $runnerPid];
        if ($intervalSeconds !== null) {
            $command[] = (string) $intervalSeconds;
        }

        // The helper needs no input and its output is not read
        $descriptors = [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']];
        $process = proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException("Could not start the heartbeat helper for job {$jobId}.");
        }

        return $process;
    }

    /**
     * Stop a heartbeat helper started by startHeartbeat().
     *
     * @param resource $process
     */
    public function stopHeartbeat($process): void
    {
        // The helper may already have exited on its own
        if (proc_get_status($process)['running']) {
            proc_terminate($process);
        }
        proc_close($process);
    }
}
