<?php

namespace Tests\Support;

use App\Common\Config\Config;
use App\Common\Database\MysqlCli;
use App\Modules\Integrity\DigitalSignatureService;
use Closure;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * A copy of the test database and of the .test folders the app writes to, and a restore that must match it.
 *
 * The dump and the file copies live in a folder from TestFiles, which the snapshot does not cover. A restore that
 * fails or does not reproduce the fingerprint taken by take() throws, so a run never goes on from a partly restored state.
 */
final class TestSnapshot
{
    // Folders under .test whose files the fingerprint covers and the restore resets
    private const FILE_FOLDERS = ['checkpoints', 'logs', 'cache'];

    /**
     * @param array<string, string> $fingerprint    table => CHECKSUM TABLE value, .test file path => SHA-256
     * @param array<string, int>    $folderModes    permissions of each copied folder, by path relative to .test
     * @param string[]              $existingFolders the covered folders that existed at take()
     */
    private function __construct(
        private string $workFolder,
        private array $fingerprint,
        private array $folderModes,
        private array $existingFolders
    ) {
    }

    /**
     * Dump the test database, copy the covered files and remember their fingerprint.
     */
    public static function take(): self
    {
        self::assertNoOpenTransaction();
        $workFolder = TestFiles::dir('snapshot');
        $dump = $workFolder . '/dump.sql';

        try {
            self::runGuardedWithLiveConfig(fn() => MysqlCli::run('mysqldump', ['--single-transaction', '--quick'], null, $dump));
            [$existingFolders, $folderModes] = self::copyFilesTo($workFolder . '/files');

            return new self($workFolder, self::fingerprint(), $folderModes, $existingFolders);
        } catch (\Throwable $error) {
            self::removeTree($workFolder);
            throw $error;
        }
    }

    /**
     * Load the dump, restore the files, clear per-process caches, then require the fingerprint to equal the saved one.
     *
     * @throws RuntimeException when the load fails, a transaction is open, or any table or file differs afterwards
     */
    public function restore(): void
    {
        self::assertNoOpenTransaction();
        // The dump only drops the tables it contains, so a table created after take() would survive the load
        self::runGuardedWithLiveConfig(fn() => self::dropAllTables());
        self::runGuardedWithLiveConfig(fn() => MysqlCli::run('mysql', [], $this->dumpFile()));
        $this->restoreFiles();

        // Cached key histories describe the rows that were just replaced
        DigitalSignatureService::clearKeyCache();

        $differences = self::differences($this->fingerprint, self::fingerprint());
        if ($differences !== []) {
            throw new RuntimeException('The restore does not match the snapshot: ' . implode('; ', $differences));
        }
    }

    /**
     * Remove the dump and the file copies once the snapshot is no longer needed.
     */
    public function discard(): void
    {
        self::removeTree($this->workFolder);
    }

    /**
     * Path of the saved dump.
     */
    public function dumpFile(): string
    {
        return $this->workFolder . '/dump.sql';
    }

    /**
     * Path of the saved copy of a file, given its path relative to .test (for tests that damage a copy).
     */
    public function filesCopyPath(string $relative): string
    {
        return $this->workFolder . '/files/' . $relative;
    }

    /**
     * The fingerprint taken by take().
     *
     * @return array<string, string>
     */
    public function savedFingerprint(): array
    {
        return $this->fingerprint;
    }

    /**
     * Fingerprint of the current state: every table's CHECKSUM TABLE value and the SHA-256 of every covered file.
     *
     * @return array<string, string> table name or .test-relative file path => value
     */
    public static function fingerprint(): array
    {
        return self::tableChecksums() + self::fileHashes();
    }

    /**
     * Run a step that starts a dump or load tool, only after TestGuard accepts the environment and database name.
     */
    public static function runGuarded(string $env, string $dbName, Closure $step): void
    {
        TestGuard::assertSafe($env, $dbName);
        $step();
    }

    // Guard the live app configuration, which is what MysqlCli connects with, immediately before the step
    private static function runGuardedWithLiveConfig(Closure $step): void
    {
        $config = require BASE_PATH . '/src/Common/Config/app.config.php';
        self::runGuarded((string) $config['app']['env'], (string) $config['database']['dbname'], $step);
    }

    // Drop every table of the test database (foreign keys are off for the drops)
    private static function dropAllTables(): void
    {
        $conn = TestDatabase::guardedDb()->getConnection();
        $conn->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($conn->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            $conn->exec('DROP TABLE `' . str_replace('`', '``', $table) . '`');
        }
        $conn->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    // The mysql client loads over its own connection and drops the tables, which waits on this connection's metadata locks
    private static function assertNoOpenTransaction(): void
    {
        if (TestDatabase::guardedDb()->getConnection()->inTransaction()) {
            throw new RuntimeException('Refusing to snapshot or restore inside an open transaction: the load would wait on its metadata lock.');
        }
    }

    // CHECKSUM TABLE of every base table; NULL means the table could not be read
    private static function tableChecksums(): array
    {
        $conn = TestDatabase::guardedDb()->getConnection();
        $tables = $conn->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN);
        $checksums = [];
        foreach ($tables as $table) {
            $value = $conn->query('CHECKSUM TABLE `' . str_replace('`', '``', $table) . '`')->fetch(\PDO::FETCH_NUM)[1] ?? null;
            if ($value === null) {
                throw new RuntimeException("CHECKSUM TABLE could not read the table {$table}.");
            }
            $checksums[$table] = (string) $value;
        }
        ksort($checksums);

        return $checksums;
    }

    // SHA-256 of every file in the covered folders, keyed by its path relative to the project (.test/...)
    private static function fileHashes(): array
    {
        $hashes = [];
        foreach (self::FILE_FOLDERS as $folder) {
            foreach (self::entriesIn(self::folderPath($folder)) as $path => $isDirectory) {
                if ($isDirectory) {
                    continue;
                }
                $hashes['.test/' . substr($path, strlen(self::testRoot()) + 1)] = hash_file('sha256', $path);
            }
        }
        ksort($hashes);

        return $hashes;
    }

    // Name every table or file that was added, removed or changed between two fingerprints
    private static function differences(array $expected, array $actual): array
    {
        $differences = [];
        foreach ($expected as $name => $value) {
            if (!array_key_exists($name, $actual)) {
                $differences[] = "{$name} is missing";
            } elseif ($actual[$name] !== $value) {
                $differences[] = "{$name} changed";
            }
        }
        foreach (array_diff_key($actual, $expected) as $name => $value) {
            $differences[] = "{$name} was added";
        }

        return $differences;
    }

    // Replace each covered folder with its saved copy, or remove it when it did not exist at take()
    private function restoreFiles(): void
    {
        foreach (self::FILE_FOLDERS as $folder) {
            $target = self::folderPath($folder);
            self::removeTree($target);
            if (!in_array($folder, $this->existingFolders, true)) {
                continue;
            }
            $this->copyTreeBack($this->workFolder . '/files/' . $folder, $target, $folder);
        }
    }

    // Copy the covered folders into $destination; returns [folders that existed, their permissions]
    private static function copyFilesTo(string $destination): array
    {
        $existing = [];
        $modes = [];
        foreach (self::FILE_FOLDERS as $folder) {
            $source = self::folderPath($folder);
            if (!is_dir($source)) {
                continue;
            }
            $existing[] = $folder;
            $modes[$folder] = fileperms($source) & 07777;
            mkdir($destination . '/' . $folder, 0777, true);
            foreach (self::entriesIn($source) as $path => $isDirectory) {
                $relative = $folder . '/' . substr($path, strlen($source) + 1);
                if ($isDirectory) {
                    mkdir($destination . '/' . $relative, 0777, true);
                    $modes[$relative] = fileperms($path) & 07777;
                    continue;
                }
                copy($path, $destination . '/' . $relative);
                touch($destination . '/' . $relative, (int) filemtime($path));
            }
        }

        return [$existing, $modes];
    }

    // Copy a saved folder back to its place under .test, with the permissions the folders had
    private function copyTreeBack(string $source, string $target, string $relativeFolder): void
    {
        mkdir($target, 0777, true);
        chmod($target, $this->folderModes[$relativeFolder]);
        foreach (self::entriesIn($source) as $path => $isDirectory) {
            $relative = substr($path, strlen($source) + 1);
            $destination = $target . '/' . $relative;
            if ($isDirectory) {
                mkdir($destination, 0777, true);
                chmod($destination, $this->folderModes[$relativeFolder . '/' . $relative]);
                continue;
            }
            copy($path, $destination);
            touch($destination, (int) filemtime($path));
        }
    }

    /**
     * Every file and folder below a folder, parents before children, never following a symbolic link.
     *
     * @return array<string, bool> absolute path => is a directory
     */
    private static function entriesIn(string $folder): array
    {
        if (!is_dir($folder)) {
            return [];
        }
        $entries = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $entry) {
            if ($entry->isLink()) {
                throw new RuntimeException('Refusing to follow a symbolic link inside the snapshot folders: ' . $entry->getPathname());
            }
            $entries[$entry->getPathname()] = $entry->isDir();
        }

        return $entries;
    }

    // Absolute path of a covered folder; refuses a name outside the three folders and a folder that is a link
    private static function folderPath(string $folder): string
    {
        $path = self::testRoot() . '/' . $folder;
        if (!in_array($folder, self::FILE_FOLDERS, true) || is_link($path)) {
            throw new RuntimeException("Refusing to use {$path} as a snapshot folder.");
        }

        return $path;
    }

    // The project's .test folder, checked to be where the app puts it
    private static function testRoot(): string
    {
        $root = rtrim(Config::testPath(''), '/');
        if ($root !== BASE_PATH . '/.test') {
            throw new RuntimeException("Refusing to use a .test folder outside the project: {$root}");
        }

        return $root;
    }

    // Delete a file, a link, or a folder with everything in it; links are removed, never followed
    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
