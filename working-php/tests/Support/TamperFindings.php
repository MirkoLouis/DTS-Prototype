<?php

namespace Tests\Support;

/**
 * Turns what one tamper tactic showed into findings; pure, so unit tests can feed it made-up observations.
 */
final class TamperFindings
{
    /**
     * The findings for one tactic. A null expectation is recorded as observed and is never a finding by itself, but the
     * freeze and no-change rules follow from what the pre-action check detected.
     *
     * @param array{
     *     expected_guard: ?bool, detected_guard: bool, expected_audit: ?bool, detected_audit: bool, channels: list<string>, expected_channels: list<string>,
     *     freeze_entry_valid: bool, row_changed: bool, entries_changed: bool,
     *     flagged: list<int>, expected_flagged: list<int>
     * } $observation
     * @return list<string>
     */
    public static function evaluate(array $observation): array
    {
        $findings = [];

        if ($observation['expected_guard'] !== null && $observation['expected_guard'] !== $observation['detected_guard']) {
            $findings[] = sprintf('guard expected %s, observed %s', self::text($observation['expected_guard']), self::text($observation['detected_guard']));
        }
        if ($observation['expected_audit'] !== null && $observation['expected_audit'] !== $observation['detected_audit']) {
            $findings[] = sprintf(
                'audit expected %s, observed %s (channels: %s)',
                self::text($observation['expected_audit']),
                self::text($observation['detected_audit']),
                implode(',', $observation['channels']) ?: 'none'
            );
        }
        $missingChannels = array_diff($observation['expected_channels'], $observation['channels']);
        if ($missingChannels !== []) {
            $findings[] = sprintf(
                'audit expected channel %s, observed channels: %s',
                implode(',', $missingChannels),
                implode(',', $observation['channels']) ?: 'none'
            );
        }
        if ($observation['detected_guard'] && !$observation['freeze_entry_valid']) {
            $findings[] = 'detected before the action, but the newest entry is not a valid system-signed System Auto-Freeze';
        }
        if (!$observation['detected_guard'] && ($observation['row_changed'] || $observation['entries_changed'])) {
            $findings[] = 'not detected before the action, but the check changed ' . ($observation['row_changed'] ? 'the document row' : 'the entry count');
        }
        if ($observation['flagged'] !== $observation['expected_flagged']) {
            $findings[] = sprintf(
                'flagged documents [%s] differ from the expected [%s]',
                implode(',', $observation['flagged']),
                implode(',', $observation['expected_flagged'])
            );
        }

        return $findings;
    }

    // The word for a detection result: detected or not detected
    private static function text(bool $value): string
    {
        return $value ? 'detected' : 'not detected';
    }
}
