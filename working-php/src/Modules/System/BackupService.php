<?php

namespace App\Modules\System;

use App\Common\Config\AppVersion;
use App\Common\Config\Config;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\HashChainService;

/**
 * Rules for database backups: where they are stored, what they are named, which tables they leave
 * out and when they expire. Shared by the backup and restore jobs and the backups page.
 */
class BackupService
{
    // Queue, cache and scheduler state belongs to the running server, not to a backup: restoring it would
    // re-run old jobs, serve stale cache entries, or replace the row of the restore job that is running
    public const EXCLUDED_TABLES = ['jobs', 'cache', 'cache_locks', 'worker_schedule'];

    private const SECONDS_PER_DAY = 86400;

    // Time limit of a backup or restore job, for set_time_limit(); it does not count time spent in the dump and
    // mysql child processes, so it says nothing about whether a working folder is still in use
    public const JOB_TIME_LIMIT_SECONDS = 1200;

    // A new working folder is not judged abandoned for this long: a job needs a moment between creating the
    // folder and locking it
    public const WORKING_DIRECTORY_GRACE_SECONDS = 60;

    // Lock handles of the working folders this process created, keyed by folder path; the operating system
    // releases each lock when the process ends, however it ends
    private static array $workingDirectoryLocks = [];

    // Under the test suite only, this environment variable set to 1 makes BACKUP_PASSWORD count as empty, so a test can
    // run without one (the same pattern as IntegrityKey::TEST_OVERRIDE_VARIABLE). A switch rather than an empty
    // value, because proc_open drops empty environment variables and the test server would never see one
    public const TEST_NO_PASSWORD_VARIABLE = 'DTS_TEST_NO_BACKUP_PASSWORD';

    // Why no backup is written: shown on the backups page, given back by Create and Restore, and thrown by the job
    public const PASSWORD_MISSING_MESSAGE = 'Backups are disabled until BACKUP_PASSWORD is set in .env: they are only written encrypted. Set it, keep a copy of it away from this server, and try again.';

    // The second entry of a backup archive: which app version and data formats wrote the dump
    public const MANIFEST_ENTRY = 'manifest.json';

    // A manifest is a few hundred bytes; a larger one is not read into memory but treated as unreadable
    public const MANIFEST_MAX_BYTES = 65536;

    private const MANIFEST_JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * The password that encrypts backup archives (AES-256), or '' when none is configured.
     */
    public static function password(): string
    {
        if (Config::isTesting() && getenv(self::TEST_NO_PASSWORD_VARIABLE) === '1') {
            return '';
        }

        return (string) Config::get('app', 'backup_password', '');
    }

    /**
     * The backup password; no backup may be written without one.
     *
     * @throws \RuntimeException when BACKUP_PASSWORD is empty
     */
    public static function requirePassword(): string
    {
        $password = self::password();
        if ($password === '') {
            throw new \RuntimeException(self::PASSWORD_MISSING_MESSAGE);
        }

        return $password;
    }

    /**
     * The folder backups are stored in, created when missing.
     *
     * The test suite uses its own folder, so a test can never delete or overwrite a real backup.
     */
    public static function directory(): string
    {
        $directory = Config::isTesting() ? Config::testPath('backups') : BASE_PATH . '/storage/app/backups';
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        return $directory;
    }

    /**
     * The folder that holds the working folders of running jobs, created when missing.
     */
    public static function temporaryRoot(): string
    {
        $directory = Config::isTesting() ? Config::testPath('temp') : BASE_PATH . '/storage/temp';
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        return $directory;
    }

    /**
     * Create a new, uniquely named folder for one job's intermediate files and return its path.
     * Only the owner can read it, because a dump holds password hashes and contact details.
     *
     * The folder is locked until the job removes it or its process ends, so another job can tell a
     * running job's folder from a leftover.
     */
    public static function workingDirectory(): string
    {
        $directory = self::temporaryRoot() . '/' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);

        // Hold an exclusive lock on the lock file for as long as the job runs
        $handle = fopen($directory . '/.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Could not lock the working folder ' . basename($directory) . '.');
        }
        self::$workingDirectoryLocks[$directory] = $handle;

        return $directory;
    }

    /**
     * Delete a working folder and everything in it.
     *
     * Does nothing unless the folder is directly inside the temporary root, so a wrong path can never delete anything else.
     */
    public static function removeWorkingDirectory(string $directory): void
    {
        // Resolve the path and refuse anything that is not a direct child of the temporary root
        $real = realpath($directory);
        $root = realpath(self::temporaryRoot());
        if ($real === false || $root === false || dirname($real) !== $root) {
            return;
        }

        // Release the lock this process holds on the folder
        foreach ([$directory, $real] as $key) {
            if (isset(self::$workingDirectoryLocks[$key])) {
                flock(self::$workingDirectoryLocks[$key], LOCK_UN);
                fclose(self::$workingDirectoryLocks[$key]);
                unset(self::$workingDirectoryLocks[$key]);
            }
        }

        self::deleteTree($real);
    }

    /**
     * Delete a folder with everything in it, dot-files and nested folders included.
     * A symbolic link is unlinked, never followed.
     */
    private static function deleteTree(string $path): void
    {
        foreach (scandir($path) ?: [] as $name) {
            // Skip the folder itself and its parent
            if ($name === '.' || $name === '..') {
                continue;
            }

            // Descend into real folders only; links and files are unlinked
            $child = $path . '/' . $name;
            if (is_dir($child) && !is_link($child)) {
                self::deleteTree($child);
                continue;
            }
            @unlink($child);
        }
        @rmdir($path);
    }

    /**
     * Whether no process holds the lock of a working folder. A folder without a lock file is not held.
     */
    private static function isUnheld(string $folder): bool
    {
        $handle = @fopen($folder . '/.lock', 'r');
        if ($handle === false) {
            return true;
        }

        // Release the probe lock at once, so the folder can be removed afterwards
        $unheld = flock($handle, LOCK_EX | LOCK_NB);
        if ($unheld) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return $unheld;
    }

    /**
     * Remove working folders left behind by a job that was killed before it could clean up.
     *
     * A folder is abandoned when no running job holds its lock and it is older than the grace period.
     *
     * @return string[] names of the removed folders
     */
    public static function clearAbandonedWorkingDirectories(int $now): array
    {
        $removed = [];
        foreach (glob(self::temporaryRoot() . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
            // A recent folder may belong to a job that has not locked it yet, and a locked one is in use
            if (filemtime($folder) >= $now - self::WORKING_DIRECTORY_GRACE_SECONDS || !self::isUnheld($folder)) {
                continue;
            }
            self::removeWorkingDirectory($folder);
            if (!is_dir($folder)) {
                $removed[] = basename($folder);
                error_log('Removed abandoned backup working folder ' . basename($folder) . '.');
            }
        }

        return $removed;
    }

    /**
     * Name of the SQL file inside a backup: database name, an optional label (such as "pre-restore"),
     * time taken, and number of documents.
     */
    public static function fileName(string $database, int $documentCount, \DateTimeInterface $at, string $label = ''): string
    {
        // Labels are fixed words chosen by the code; anything else is reduced to safe file-name characters
        $label = preg_replace('/[^A-Za-z0-9-]/', '', $label);

        return $database . '_' . ($label !== '' ? $label . '_' : '') . $at->format('Y_m_d_His') . '_' . $documentCount . '.sql';
    }

    /**
     * The manifest written into a backup: the app version and data formats that wrote it, when, and from which database.
     *
     * @return array{app_version: string, log_format: int, chain_seal_format: int, created_at: string, database: string}
     * @throws \RuntimeException when the VERSION file is missing or holds no version
     */
    public static function manifest(string $database, \DateTimeImmutable $createdAt): array
    {
        return [
            'app_version' => AppVersion::current(),
            'log_format' => HashChainService::LOG_FORMAT_VERSION,
            'chain_seal_format' => ChainSealService::CHAIN_SEAL_VERSION,
            'created_at' => $createdAt->setTimezone(new \DateTimeZone(HashChainService::APP_TIMEZONE))->format(DATE_ATOM),
            'database' => $database,
        ];
    }

    /**
     * Zip a dump file into a backup archive, encrypted with AES-256 when a password is given.
     *
     * A dump holds password hashes, wrapped signing keys and clients' contact details, so an archive
     * that leaves the server should be unreadable without the password. Every step is checked: a zip
     * that could not be written completely (for example on a full disk) is removed, so nothing that
     * looks like a backup is left behind. The dump is always the first entry; a manifest, when given,
     * is the second, encrypted the same way (AES-256 entries are authenticated, so it cannot be edited
     * without the password).
     *
     * @throws \RuntimeException when the archive cannot be created or completed
     */
    public static function archive(string $sqlPath, string $zipPath, string $password = '', ?array $manifest = null): void
    {
        $entry = basename($sqlPath);
        $manifestJson = $manifest === null ? null : json_encode($manifest, self::MANIFEST_JSON_FLAGS);
        $zip = new \ZipArchive();
        $written = is_file($sqlPath)
            && $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true
            && $zip->addFile($sqlPath, $entry)
            && self::encryptEntry($zip, $entry, $password)
            && ($manifestJson === null || ($zip->addFromString(self::MANIFEST_ENTRY, $manifestJson) && self::encryptEntry($zip, self::MANIFEST_ENTRY, $password)))
            && $zip->close();

        // Success means the zip exists and holds the dump
        if ($written && is_file($zipPath) && filesize($zipPath) > 0) {
            return;
        }

        @unlink($zipPath);
        throw new \RuntimeException('Could not write the backup archive ' . basename($zipPath) . '.');
    }

    /**
     * Mark an archive entry for AES-256 encryption; with no password there is nothing to do.
     */
    private static function encryptEntry(\ZipArchive $zip, string $entry, string $password): bool
    {
        return $password === '' || $zip->setEncryptionName($entry, \ZipArchive::EM_AES_256, $password);
    }

    /**
     * Read a backup's manifest without extracting anything.
     *
     * Returns null when the archive has none (made before manifests existed), otherwise the decoded object.
     * A manifest over MANIFEST_MAX_BYTES, not valid JSON, or not a JSON object gives ['invalid' => reason].
     * The version in it is not checked here (see manifestVersion()).
     *
     * @throws \RuntimeException when the archive cannot be opened or the manifest cannot be decrypted with this password
     */
    public static function readManifest(string $zipPath, string $password): ?array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Could not open the backup archive ' . basename($zipPath) . '.');
        }

        try {
            // The size comes from the archive's directory, so an oversized manifest is never decrypted or loaded
            $stat = $zip->statName(self::MANIFEST_ENTRY);
            if ($stat === false) {
                return null;
            }
            if ($stat['size'] > self::MANIFEST_MAX_BYTES) {
                return ['invalid' => 'the manifest is larger than ' . self::MANIFEST_MAX_BYTES . ' bytes'];
            }

            if ($password !== '') {
                $zip->setPassword($password);
            }

            // The length cap holds even if the directory understates the entry's size
            $json = @$zip->getFromName(self::MANIFEST_ENTRY, self::MANIFEST_MAX_BYTES);
            if ($json === false) {
                throw new \RuntimeException('Could not read the backup manifest. Is BACKUP_PASSWORD the one it was created with?');
            }

            return self::decodeManifest($json);
        } finally {
            $zip->close();
        }
    }

    /**
     * Decode a manifest's text into an array, or ['invalid' => reason] when it is not a JSON object.
     */
    private static function decodeManifest(string $json): array
    {
        try {
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['invalid' => 'the manifest is not valid JSON'];
        }

        // Decoded as objects first, so a JSON list (which PHP also turns into an array) is told apart from an object
        if (!$decoded instanceof \stdClass) {
            return ['invalid' => 'the manifest is not a JSON object'];
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The app version a manifest names, or null when it names none or not as MAJOR.MINOR.PATCH.
     */
    public static function manifestVersion(array $manifest): ?string
    {
        $version = $manifest['app_version'] ?? null;

        return is_string($version) ? AppVersion::parse($version) : null;
    }

    /**
     * Extract the dump from a backup archive into a folder and return its path.
     *
     * Only an archive holding exactly one .sql file with a plain name, plus an optional manifest.json,
     * is accepted, so a crafted archive can never write outside the folder or drop another kind of
     * file into it. Only the .sql file is extracted. An archive made before encryption was turned on
     * is read without the password.
     *
     * @throws \RuntimeException when the archive is not a backup, or cannot be read with this password
     */
    public static function extract(string $zipPath, string $directory, string $password = ''): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Could not open the backup archive ' . basename($zipPath) . '.');
        }

        try {
            $entry = self::dumpEntry($zip);
            if ($entry === null) {
                throw new \RuntimeException('The backup archive ' . basename($zipPath) . ' has unexpected contents.');
            }

            if ($password !== '') {
                $zip->setPassword($password);
            }

            // A wrong password can leave an empty or partial file, which must not stay
            $target = $directory . '/' . $entry;
            if (!@$zip->extractTo($directory, $entry) || !is_file($target)) {
                @unlink($target);
                throw new \RuntimeException('Could not extract the backup. Is BACKUP_PASSWORD the one it was created with?');
            }

            return $target;
        } finally {
            $zip->close();
        }
    }

    /**
     * The dump's entry name, or null unless the archive holds one bare-named .sql entry and at most one
     * entry named exactly manifest.json, nothing else.
     */
    private static function dumpEntry(\ZipArchive $zip): ?string
    {
        // A dump and a manifest at most; checked first, so a crafted archive with many entries is not walked
        if ($zip->numFiles < 1 || $zip->numFiles > 2) {
            return null;
        }

        // Sort the entries into manifests and everything else
        $others = [];
        $manifests = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            if ($name === self::MANIFEST_ENTRY) {
                $manifests++;
                continue;
            }
            $others[] = $name;
        }

        $entry = $others[0] ?? '';
        $isDump = count($others) === 1 && $entry !== '' && basename($entry) === $entry && str_ends_with($entry, '.sql');

        return $isDump && $manifests <= 1 ? $entry : null;
    }

    /**
     * Delete backups older than the age limit, always keeping the newest one.
     *
     * @param int $keepDays days a backup is kept; zero or less turns expiry off
     * @return string[] names of the deleted files
     */
    public static function expire(string $directory, int $keepDays, int $now): array
    {
        // Expiry is off, or there is nothing to expire
        $files = glob($directory . '/*.zip') ?: [];
        if ($keepDays <= 0 || $files === []) {
            return [];
        }

        // Newest first; the newest backup is never deleted, so at least one always exists
        usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
        array_shift($files);

        $cutoff = $now - $keepDays * self::SECONDS_PER_DAY;
        $deleted = [];
        foreach ($files as $file) {
            // Only backups past the limit go, and only those that were actually removed are reported
            if (filemtime($file) < $cutoff && unlink($file)) {
                $deleted[] = basename($file);
            }
        }

        return $deleted;
    }
}
