<?php

namespace Tests\Support;

use App\Common\Config\Config;
use App\Common\Middleware\CacheMiddleware;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use PDO;
use RuntimeException;

/**
 * Gives every suite run a fresh test database and an empty .test folder.
 * The drop is destructive, so TestGuard runs immediately before it and the name comes only from the testing config.
 * Runs share that database and folder, so a run holds a MySQL named lock on it from begin() to end(), and a second
 * run is refused instead of dropping the first one's data.
 */
class TestLifecycle
{
    // Connection that holds the run locks. MySQL frees a named lock when its connection closes, so the lock also ends
    // with a run that crashed or was killed. Kept for the whole process; forked children SIGKILL themselves, so they
    // never close it
    private static ?PDO $lockConnection = null;

    /**
     * Name of the MySQL lock a run holds on the given test database.
     */
    public static function lockName(string $databaseName): string
    {
        return 'dts_test_run:' . $databaseName;
    }

    /**
     * Take the run lock, drop and recreate the test database, then empty the .test folder.
     *
     * @throws RuntimeException when another run holds the lock; nothing is dropped
     */
    public static function begin(array $dbConfig): void
    {
        // Checked before the drop: the other run's database and files stay as they are
        self::acquireRunLock($dbConfig);

        // Guard, then drop and create over a server-level connection
        self::dropDatabase($dbConfig);
        $name = (string) $dbConfig['dbname'];
        self::serverPdo($dbConfig)->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');

        // Start from empty artifact locations (directories are recreated, the result file is not)
        self::removeArtifacts();
        mkdir(CacheMiddleware::cacheDir(), 0755, true);
        mkdir(ChainCheckpointJob::directory(), 0755, true);
    }

    /**
     * Drop the test database, remove the .test folder, then release the run lock.
     */
    public static function end(array $dbConfig): void
    {
        self::dropDatabase($dbConfig);
        self::removeArtifacts();
        self::releaseRunLock((string) $dbConfig['dbname']);
    }

    /**
     * Take the run lock without waiting.
     *
     * @throws RuntimeException naming the database and the connection that holds it when another run has it
     */
    private static function acquireRunLock(array $dbConfig): void
    {
        self::$lockConnection ??= self::serverPdo($dbConfig);
        $name = (string) $dbConfig['dbname'];

        // GET_LOCK nests within one connection, and a nested lock would outlive the single release in end()
        $own = self::$lockConnection->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
        $own->execute([self::lockName($name)]);
        if ((int) $own->fetchColumn() === 1) {
            return;
        }

        $lock = self::$lockConnection->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([self::lockName($name)]);
        if ((int) $lock->fetchColumn() === 1) {
            return;
        }

        $holder = self::$lockConnection->prepare('SELECT IS_USED_LOCK(?)');
        $holder->execute([self::lockName($name)]);
        $connectionId = $holder->fetchColumn() ?: 'unknown';
        throw new RuntimeException(
            "Another test run is using the database {$name} (MySQL connection {$connectionId} holds the lock "
            . self::lockName($name) . '). Wait for it to finish: two runs at once drop and reset each other\'s '
            . 'database and .test folder.'
        );
    }

    /**
     * Release the run lock taken by begin(); end() calls it, and tests that call begin() without end() call it too.
     */
    public static function releaseRunLock(string $databaseName): void
    {
        if (self::$lockConnection === null) {
            return;
        }
        self::$lockConnection->prepare('SELECT RELEASE_LOCK(?)')->execute([self::lockName($databaseName)]);
    }

    /**
     * Run the guard and drop the database in one step, so no drop can bypass the guard.
     */
    private static function dropDatabase(array $dbConfig): void
    {
        // The guard must pass for this exact name immediately before the drop
        $name = (string) $dbConfig['dbname'];
        TestGuard::assertSafe('testing', $name);
        self::serverPdo($dbConfig)->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }

    /**
     * Connect to the server with no database selected.
     */
    private static function serverPdo(array $c): PDO
    {
        return new PDO(
            "mysql:host={$c['host']};port={$c['port']};charset=utf8mb4",
            $c['user'],
            $c['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    /**
     * Delete the .test folder, which holds every file the suite creates; refuses any other path.
     */
    private static function removeArtifacts(): void
    {
        // The path comes from the app's own helper and must be the .test folder inside the project
        $path = rtrim(Config::testPath(''), '/');
        if ($path !== BASE_PATH . '/.test') {
            throw new RuntimeException("Refusing to delete a path that is not the .test folder: {$path}");
        }
        self::removePath($path);
    }

    /**
     * Remove a file, or a directory with everything inside it.
     */
    private static function removePath(string $path): void
    {
        // Nothing to do when absent
        if (!file_exists($path) && !is_link($path)) {
            return;
        }

        // Files and symlinks are unlinked; directories are emptied first
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        foreach (scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removePath($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
