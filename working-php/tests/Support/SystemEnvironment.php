<?php

namespace Tests\Support;

use App\Common\Config\Config;
use App\Modules\Documents\TrackingCodeUtil;
use App\Research\ResultWriter;

/**
 * The system test's environment check: the web server limits of PHP-FPM, refusal of test-only hooks, and the
 * description of the environment that goes to environment.json.
 */
final class SystemEnvironment
{
    // Folders searched for the PHP-FPM binary after PATH
    private const FPM_FALLBACK_DIRECTORIES = ['/usr/sbin'];

    // Variable that points the HTTP tests at an external server; the system test starts its own with the FPM limits
    private const EXTERNAL_SERVER_VARIABLE = 'TEST_BASE_URL';

    // Prefix of the variables that switch test-only hooks on
    private const TEST_HOOK_PREFIX = 'DTS_TEST_';

    /**
     * The memory_limit and max_execution_time from the text `php-fpm -i` prints, as the local value of each.
     *
     * @return array{memory_limit: string, max_execution_time: string}
     * @throws \RuntimeException when a limit is missing
     */
    public static function parseFpmLimits(string $phpInfo): array
    {
        $limits = [];
        foreach (['memory_limit', 'max_execution_time'] as $name) {
            // Lines read "name => local value => master value"
            if (preg_match('/^' . $name . ' => (.*?) => (.*)$/m', $phpInfo, $match) !== 1) {
                throw new \RuntimeException("The PHP-FPM information has no $name line.");
            }
            $limits[$name] = trim($match[1]);
        }

        return $limits;
    }

    /**
     * The limits of the installed PHP-FPM that matches this PHP's major.minor version.
     *
     * @return array{memory_limit: string, max_execution_time: string}
     * @throws \RuntimeException when there is no binary, it fails, or its output has no limit
     */
    public static function fpmLimits(): array
    {
        return self::parseFpmLimits(self::runBinary(self::fpmBinary(), ['-i']));
    }

    /**
     * Refuse an external server and every set DTS_TEST_* variable; an empty value counts as not set.
     *
     * @param array<string,mixed> $env
     * @throws \RuntimeException naming each variable
     */
    public static function assertNoTestHooks(array $env): void
    {
        $set = [];
        foreach ($env as $name => $value) {
            $isHook = $name === self::EXTERNAL_SERVER_VARIABLE || str_starts_with((string) $name, self::TEST_HOOK_PREFIX);
            if ($isHook && $value !== '' && $value !== null && $value !== false) {
                $set[] = (string) $name;
            }
        }
        if ($set !== []) {
            throw new \RuntimeException('Unset these variables before the system test: ' . implode(', ', $set) . '. The run starts its own server and uses no test-only hooks.');
        }
    }

    /**
     * Remove the in-process test hooks that outlive a test: the tracking-code override.
     * TrackingCodeUtil offers no way to read its override, only to clear it, so this clears it.
     */
    public static function removeInProcessOverrides(): void
    {
        TrackingCodeUtil::setTestOverride(null);
    }

    /**
     * Compare the test database with the project database, as the result that goes into the description.
     * A schema that cannot be read is recorded as an error, so the description stays complete.
     *
     * @return array{compared_with: string, status: string, differences: list<string>, error: ?string}
     */
    public static function compareSchemas(string $testDatabase, string $referenceDatabase): array
    {
        $result = ['compared_with' => $referenceDatabase, 'status' => 'equal', 'differences' => [], 'error' => null];
        try {
            $result['differences'] = SchemaSignature::differences(SchemaSignature::of($referenceDatabase), SchemaSignature::of($testDatabase));
        } catch (\RuntimeException $e) {
            return ['status' => 'error', 'error' => $e->getMessage()] + $result;
        }
        if ($result['differences'] !== []) {
            $result['status'] = 'different';
        }

        return $result;
    }

    /**
     * The content of environment.json. It holds no credentials, no full export path and no section names.
     * $schemaComparison is computed here (test database against the setting's database) unless the caller passes it.
     *
     * @param array{memory_limit: string, max_execution_time: string} $fpmLimits
     * @param array<string,mixed>|null $schemaComparison the result of compareSchemas(), when already computed
     * @return array<string,mixed>
     */
    public static function describe(SystemTestSettings $settings, array $fpmLimits, ?array $schemaComparison = null): array
    {
        $db = TestDatabase::guardedDb();
        $testDatabase = (string) $db->query('SELECT DATABASE()')->fetchColumn();

        return [
            'php' => [
                'cli' => ['version' => PHP_VERSION, 'build' => self::versionLine(PHP_BINARY)],
                'fpm' => ['version_line' => self::fpmVersionLine()],
            ],
            'mysql' => self::mysqlValues($db),
            'git' => ResultWriter::gitDescribe(),
            'fpm_limits' => $fpmLimits,
            'schema' => $schemaComparison ?? self::compareSchemas($testDatabase, $settings->compareDatabase),
            'settings' => [
                'export_file' => basename($settings->exportPath),
                'compare_database' => $settings->compareDatabase,
                'documents' => $settings->documents,
                'seed' => $settings->seed,
            ],
            'known_differences' => [
                'server' => 'PHP built-in server instead of NGINX with PHP-FPM',
                'database_name' => "$testDatabase instead of {$settings->compareDatabase}",
                'integrity_keys' => 'test keys instead of the project keys',
                'pin_cache' => 'Security PIN cache of ' . Config::get('app', 'pin_cache_duration') . ' s in the test configuration',
                'rate_limit' => 'rate limiting turned off',
            ],
        ];
    }

    /**
     * The path of the PHP-FPM binary for this PHP's major.minor version, from PATH or /usr/sbin.
     */
    private static function fpmBinary(): string
    {
        $directories = array_merge(array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH'))), self::FPM_FALLBACK_DIRECTORIES);

        return self::findFpmBinary(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $directories);
    }

    /**
     * The first executable php-fpm<version> in the folders.
     *
     * @param list<string> $directories
     * @throws \RuntimeException when none has it
     */
    public static function findFpmBinary(string $version, array $directories): string
    {
        foreach ($directories as $directory) {
            $candidate = rtrim($directory, '/') . "/php-fpm$version";
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        throw new \RuntimeException("No php-fpm$version binary found in PATH or " . implode(', ', self::FPM_FALLBACK_DIRECTORIES) . '.');
    }

    /**
     * Run a binary with an argument array (no shell) and return its output.
     *
     * @param list<string> $arguments
     * @throws \RuntimeException with the binary's stderr when it cannot run or exits with an error
     */
    public static function runBinary(string $binary, array $arguments): string
    {
        $process = proc_open([$binary, ...$arguments], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException("Could not start $binary.");
        }
        $output = (string) stream_get_contents($pipes[1]);
        $errors = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new \RuntimeException("$binary exited with code $exitCode: " . ($errors === '' ? 'no error output' : $errors));
        }

        return $output;
    }

    /**
     * The first line of a binary's -v output (version and build date).
     */
    private static function versionLine(string $binary): string
    {
        return strtok(self::runBinary($binary, ['-v']), "\n") ?: 'unknown';
    }

    /**
     * The FPM binary's version line, or the reason it is unavailable (the check itself fails earlier in a run).
     */
    private static function fpmVersionLine(): string
    {
        try {
            return self::versionLine(self::fpmBinary());
        } catch (\RuntimeException $e) {
            return 'unavailable: ' . $e->getMessage();
        }
    }

    /**
     * MySQL version and the global sql_mode, isolation level and time zone, read on the guarded test connection.
     *
     * @return array<string,string>
     */
    private static function mysqlValues(\App\Common\Database\Database $db): array
    {
        $row = $db->query('SELECT VERSION() AS version, @@GLOBAL.sql_mode AS sql_mode, @@GLOBAL.transaction_isolation AS transaction_isolation, @@GLOBAL.time_zone AS time_zone, @@GLOBAL.system_time_zone AS system_time_zone')->fetch(\PDO::FETCH_ASSOC);

        return array_map('strval', $row);
    }
}
