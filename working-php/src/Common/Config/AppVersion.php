<?php

namespace App\Common\Config;

/**
 * The application's version, read from the VERSION file in working-php/ (its single source).
 */
final class AppVersion
{
    /**
     * The version this code is.
     *
     * @throws \RuntimeException when the VERSION file is missing or holds no version
     */
    public static function current(): string
    {
        return self::fromFile(BASE_PATH . '/VERSION');
    }

    /**
     * The version held in a file.
     *
     * @throws \RuntimeException naming the path when the file is missing or holds no version
     */
    public static function fromFile(string $path): string
    {
        $text = is_file($path) ? @file_get_contents($path) : false;
        $version = $text === false ? null : self::parse($text);
        if ($version === null) {
            throw new \RuntimeException("No version (MAJOR.MINOR.PATCH) in {$path}.");
        }

        return $version;
    }

    /**
     * The version in a text, trimmed, or null unless it is exactly MAJOR.MINOR.PATCH.
     */
    public static function parse(string $text): ?string
    {
        $version = trim($text);

        return preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 ? $version : null;
    }

    /**
     * Whether one version is newer than another, comparing each part as a number.
     */
    public static function isNewer(string $version, string $than): bool
    {
        return version_compare($version, $than, '>');
    }
}
