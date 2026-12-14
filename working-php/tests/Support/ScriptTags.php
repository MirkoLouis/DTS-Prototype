<?php

namespace Tests\Support;

/**
 * Finds the script tags the layouts write with asset() (a ?v= file-time version on every URL).
 */
class ScriptTags
{
    /**
     * Byte offset of the tag loading the given script, or false when the page has none.
     */
    public static function position(string $html, string $path, bool $defer = true): int|false
    {
        $pattern = '#<script src="' . preg_quote($path, '#') . '\?v=[0-9a-f]+"' . ($defer ? ' defer' : '') . '></script>#';

        return preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : false;
    }

    /**
     * How many tags load the given script.
     */
    public static function count(string $html, string $path, bool $defer = true): int
    {
        return preg_match_all('#<script src="' . preg_quote($path, '#') . '\?v=[0-9a-f]+"' . ($defer ? ' defer' : '') . '></script>#', $html);
    }
}
