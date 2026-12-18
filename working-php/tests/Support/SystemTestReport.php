<?php

namespace Tests\Support;

/**
 * The text summary of a system test run for the thesis section. It holds figures, purpose categories and tactic names
 * only: never a section or department name, a document title or a guest name, whatever the input arrays contain.
 */
final class SystemTestReport
{
    // Why a tactic may flag documents other than the tampered one
    private const OTHER_DOCUMENTS_REASON = 'it replaces the signers\' public keys from before the document\'s first entry, so genuine entries those accounts signed on other documents in that period no longer verify';

    // What the Verified Percentage column counts, so a detected tactic at 100.00% is not read as a miss
    private const VERIFIED_PERCENTAGE_NOTE = 'The Verified Percentage counts log entries whose hash, link or signature fails. Changes to the document row, the seals or a deleted entry are reported by the audit\'s other checks (live state, chain seal, entry seal, checkpoint), so a tactic can be detected at 100.00%.';

    /**
     * The Markdown summary.
     *
     * @param array<string,mixed> $run figures of the run, with 'findings' as a list of strings
     * @param list<array<string,mixed>> $tactics one result per tactic, with the keys of system-test-tamper.csv and 'findings'
     * @param list<array<string,mixed>> $drawn the installed documents; only 'purpose' and the length of 'route' are read
     */
    public static function summary(array $run, array $tactics, array $drawn): string
    {
        $lines = array_merge(
            self::heading($run),
            self::figures($run),
            self::distributions($drawn),
            self::tacticTable($tactics),
            self::otherDocuments($tactics),
            self::findingList($run['findings'])
        );

        return implode("\n", $lines) . "\n";
    }

    // The first lines: the verdict, so a reader cannot miss a failure
    private static function heading(array $run): array
    {
        $count = count($run['findings']);
        if ($count > 0) {
            return ["# System test: NOT PASSED ({$count} " . ($count === 1 ? 'finding' : 'findings') . ')', ''];
        }

        return ['# System test: passed', ''];
    }

    // The figures of the run
    private static function figures(array $run): array
    {
        return [
            '## Run',
            '',
            "- Documents: {$run['documents']} (seed {$run['seed']}), commit {$run['git_commit']}, {$run['run_at']}, duration {$run['duration_s']} s",
            "- Hand-offs (receipts recorded by scanning, one per route step plus the receipt back before release): {$run['hand_offs']}",
            "- Signed actions: {$run['signed_actions']}",
            "- Wrong-department refusals: {$run['wrong_department_refusals']}",
            "- Log entries: {$run['log_entries']}",
            "- Signatures checked: {$run['signatures_checked']}, failed: {$run['signatures_failed']}",
            '- Verified Percentage: ' . number_format((float) $run['verified_percentage'], 2, '.', '') . '% (integrity audit of the untampered run)',
            "- Tactics as expected: {$run['tactics_as_expected']} of {$run['tactics_run']}",
            "- Automatic freezes with a valid system-signed entry: {$run['automatic_freezes']}",
            '',
        ];
    }

    // Drawn documents by purpose category and by number of route steps
    private static function distributions(array $drawn): array
    {
        $byPurpose = array_count_values(array_map(fn(array $document) => (string) $document['purpose'], $drawn));
        ksort($byPurpose);
        $bySteps = array_count_values(array_map(fn(array $document) => count($document['route']), $drawn));
        ksort($bySteps);

        $lines = ['## Documents by purpose category', '', '| Purpose category | Documents |', '| --- | ---: |'];
        foreach ($byPurpose as $purpose => $count) {
            $lines[] = "| {$purpose} | {$count} |";
        }
        array_push($lines, '', '## Documents by route length', '', '| Route steps | Documents |', '| ---: | ---: |');
        foreach ($bySteps as $steps => $count) {
            $lines[] = "| {$steps} | {$count} |";
        }
        $lines[] = '';

        return $lines;
    }

    // One row per tactic
    private static function tacticTable(array $tactics): array
    {
        $lines = [
            '## Tactics',
            '',
            '| Tactic | Pre-action expected | Pre-action observed | Audit expected | Audit observed | Documents flagged | Verified Percentage | Failed entries | Result |',
            '| --- | --- | --- | --- | --- | ---: | ---: | ---: | --- |',
        ];
        foreach ($tactics as $tactic) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s | %d | %s%% | %d | %s |',
                $tactic['tactic'],
                self::expectation($tactic['expected_guard']),
                self::observation($tactic['detected_guard']),
                self::expectation($tactic['expected_audit']),
                self::observation($tactic['detected_audit']),
                $tactic['documents_flagged'],
                number_format((float) $tactic['verified_percentage'], 2, '.', ''),
                $tactic['failed_entries'],
                $tactic['as_expected'] ? 'as expected' : 'FINDING'
            );
        }
        array_push($lines, '', self::VERIFIED_PERCENTAGE_NOTE, '');

        return $lines;
    }

    // The tactics whose audit flagged more than the tampered document, apart, with the reason
    private static function otherDocuments(array $tactics): array
    {
        $lines = ['## Tactics that flag other documents', ''];
        $listed = false;
        foreach ($tactics as $tactic) {
            if ($tactic['documents_flagged'] <= 1 && $tactic['expected_documents_flagged'] <= 1) {
                continue;
            }
            $listed = true;
            $reason = $tactic['expected_documents_flagged'] > 1
                ? self::OTHER_DOCUMENTS_REASON
                : 'not expected: see the findings';
            $lines[] = sprintf(
                '- `%s` flagged %d documents (expected %d): %s.',
                $tactic['tactic'],
                $tactic['documents_flagged'],
                $tactic['expected_documents_flagged'],
                $reason
            );
        }
        if (!$listed) {
            $lines[] = 'No tactic flagged a document other than the tampered one.';
        }
        $lines[] = '';

        return $lines;
    }

    // The findings, when there are any
    private static function findingList(array $findings): array
    {
        if ($findings === []) {
            return [];
        }

        return array_merge(['## Findings', ''], array_map(fn(string $finding) => "- {$finding}", $findings), ['']);
    }

    // The expectation of a layer: null means the matrix does not decide
    private static function expectation(?bool $expected): string
    {
        return $expected === null ? 'undecided' : self::observation($expected);
    }

    // The word for a detection result: detected or not detected
    private static function observation(bool $detected): string
    {
        return $detected ? 'detected' : 'not detected';
    }
}
