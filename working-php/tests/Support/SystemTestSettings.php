<?php

namespace Tests\Support;

/**
 * The system test's settings, read from the environment; a missing or invalid one is refused with its name.
 */
final class SystemTestSettings
{
    public const DEFAULT_DOCUMENTS = 100;
    public const DEFAULT_SEED = 1;

    /**
     * Hold validated settings; use fromEnvironment().
     */
    private function __construct(
        public readonly string $exportPath,
        public readonly string $compareDatabase,
        public readonly int $documents,
        public readonly int $seed,
    ) {
    }

    /**
     * Read and validate SYSTEM_EXPORT, SYSTEM_COMPARE_DB, SYSTEM_DOCS and SYSTEM_SEED.
     *
     * @param array<string,mixed> $env
     * @throws \RuntimeException naming the setting and the reason
     */
    public static function fromEnvironment(array $env, string $testDatabase): self
    {
        $exportPath = self::required($env, 'SYSTEM_EXPORT');
        if (!is_file($exportPath) || !is_readable($exportPath)) {
            throw new \RuntimeException("SYSTEM_EXPORT is not a readable file: $exportPath");
        }

        $compareDatabase = self::required($env, 'SYSTEM_COMPARE_DB');
        // The name is used in a query against information_schema, so only word characters are allowed
        if (preg_match('/^[A-Za-z0-9_]+$/D', $compareDatabase) !== 1) {
            throw new \RuntimeException('SYSTEM_COMPARE_DB may contain only letters, digits and underscore.');
        }
        // MySQL names the database case-insensitively on some systems, so compare without case
        if (strcasecmp($compareDatabase, $testDatabase) === 0) {
            throw new \RuntimeException("SYSTEM_COMPARE_DB must not be the test database ($testDatabase): the comparison would always pass.");
        }

        return new self(
            $exportPath,
            $compareDatabase,
            self::number($env, 'SYSTEM_DOCS', self::DEFAULT_DOCUMENTS, 1),
            self::number($env, 'SYSTEM_SEED', self::DEFAULT_SEED, 0),
        );
    }

    /**
     * A required setting: present and not empty.
     */
    private static function required(array $env, string $name): string
    {
        $value = $env[$name] ?? '';
        if (!is_string($value) || $value === '') {
            throw new \RuntimeException("$name is required and is missing or empty.");
        }

        return $value;
    }

    /**
     * An optional whole number: unset or empty gives the default, a present invalid value is refused.
     */
    private static function number(array $env, string $name, int $default, int $minimum): int
    {
        $value = $env[$name] ?? '';
        if ($value === '') {
            return $default;
        }
        // Digits only (at most 18, so the value fits an int); no sign, space or fraction
        if (!is_string($value) || preg_match('/^[0-9]{1,18}$/D', $value) !== 1 || (int) $value < $minimum) {
            throw new \RuntimeException("$name must be a whole number of at least $minimum, got '" . (is_string($value) ? $value : gettype($value)) . "'.");
        }

        return (int) $value;
    }
}
