<?php

namespace App\Common\Utils;

/**
 * A small JSON object file read under a shared lock and changed under an exclusive one.
 *
 * For state that a web request and a background job both change (read-modify-write): without the lock one of two
 * concurrent writers silently loses its change, and a reader can see a half-written file.
 */
class LockedJsonFile
{
    /**
     * The file's JSON object as an array, or null when the file is missing or does not hold a JSON object.
     */
    public static function read(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return null;
        }
        flock($handle, LOCK_SH);
        try {
            return self::decode((string) stream_get_contents($handle));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Replace the file's contents with the given data.
     */
    public static function write(string $path, array $data): void
    {
        self::change($path, fn () => $data);
    }

    /**
     * Read, change and write the file under one exclusive lock; the callback gets the current data (null when there is
     * none) and returns the new data, or null to leave the file as it is.
     *
     * @param callable(?array): ?array $update
     */
    public static function change(string $path, callable $update): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $handle = fopen($path, 'c+');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open {$path}.");
        }
        flock($handle, LOCK_EX);
        try {
            $new = $update(self::decode((string) stream_get_contents($handle)));
            if ($new !== null) {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, json_encode($new));
                fflush($handle);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The JSON object in the text as an array, or null for anything else.
     */
    private static function decode(string $contents): ?array
    {
        $data = json_decode($contents, true);

        return is_array($data) ? $data : null;
    }
}
