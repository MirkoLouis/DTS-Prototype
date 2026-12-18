<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTestReport;

/**
 * The text summary of a system test run: its figures, its distributions and what it must leave out.
 */
class SystemTestReportTest extends TestCase
{
    private const SECTION_ONE = 'Zebra Records Section';
    private const SECTION_TWO = 'Quokka Supply Office';

    // A passing run of two documents; the inputs hold section names, titles and guest names the summary must not repeat
    private function runFigures(array $changes = []): array
    {
        return array_merge([
            'documents' => 2, 'seed' => 1, 'hand_offs' => 7, 'signed_actions' => 20, 'wrong_department_refusals' => 3,
            'log_entries' => 16, 'signatures_checked' => 16, 'signatures_failed' => 0, 'verified_percentage' => 100.0,
            'tactics_run' => 2, 'tactics_as_expected' => 2, 'automatic_freezes' => 2, 'findings' => [],
            'duration_s' => 12.5, 'git_commit' => 'abc1234', 'run_at' => '2026-12-18T10:00:00+08:00',
        ], $changes);
    }

    // Two tactic results; the second plants keys and flags other documents
    private function tactics(): array
    {
        return [
            $this->tactic('edit_title', 1, 1),
            $this->tactic('rewrite_whole_chain_with_attacker_keys', 5, 5),
        ];
    }

    // One tactic result
    private function tactic(string $name, int $flagged, int $expectedFlagged, array $changes = []): array
    {
        return array_merge([
            'tactic' => $name, 'layer' => 'documents', 'tracking_code' => 'TC-1', 'expected_guard' => true, 'detected_guard' => true,
            'expected_audit' => true, 'detected_audit' => true, 'channels' => 'live_state', 'documents_flagged' => $flagged,
            'expected_documents_flagged' => $expectedFlagged, 'verified_percentage' => 97.5, 'failed_entries' => 4, 'as_expected' => true,
            'findings' => [],
        ], $changes);
    }

    // Two drawn documents with section names, titles and guest names
    private function drawn(): array
    {
        return [
            ['title' => 'Budget of the Mango Project', 'guest_name' => 'Pedro Quimby', 'department' => self::SECTION_ONE, 'purpose' => 'Request', 'route' => [self::SECTION_ONE, self::SECTION_TWO]],
            ['title' => 'Leave of Ana Reyes', 'guest_name' => 'Ana Reyes', 'department' => self::SECTION_TWO, 'purpose' => 'Request', 'route' => [self::SECTION_TWO]],
            ['title' => 'Another title', 'guest_name' => 'Jo Dela Cruz', 'department' => self::SECTION_TWO, 'purpose' => 'Report', 'route' => [self::SECTION_ONE, self::SECTION_TWO, self::SECTION_ONE]],
        ];
    }

    // The figures of the run are in the text
    public function test_summary_states_the_run_figures(): void
    {
        $summary = SystemTestReport::summary($this->runFigures(), $this->tactics(), $this->drawn());

        $this->assertStringContainsString('Verified Percentage: 100.00%', $summary);
        $this->assertStringContainsString('Hand-offs (receipts recorded by scanning, one per route step plus the receipt back before release): 7', $summary);
        $this->assertStringContainsString('Wrong-department refusals: 3', $summary);
        $this->assertStringContainsString('Signed actions: 20', $summary);
        $this->assertStringContainsString('Tactics as expected: 2 of 2', $summary);
        $this->assertStringContainsString('passed', strtolower(strtok($summary, "\n")));
    }

    // Documents are counted by purpose category and by number of route steps
    public function test_summary_gives_documents_by_purpose_and_route_length(): void
    {
        $summary = SystemTestReport::summary($this->runFigures(['documents' => 3]), $this->tactics(), $this->drawn());

        $this->assertStringContainsString('| Request | 2 |', $summary);
        $this->assertStringContainsString('| Report | 1 |', $summary);
        $this->assertStringContainsString('| 1 | 1 |', $summary);
        $this->assertStringContainsString('| 2 | 1 |', $summary);
        $this->assertStringContainsString('| 3 | 1 |', $summary);
    }

    // No section, department, title or guest name reaches the text, even when the inputs hold them
    public function test_summary_contains_no_section_name(): void
    {
        $run = $this->runFigures(['findings' => ['edit_title: guard expected detected, observed not detected']]);
        $tactics = [$this->tactic('edit_title', 1, 1, ['as_expected' => false, 'findings' => ['guard expected detected, observed not detected']])];
        $summary = SystemTestReport::summary($run, $tactics, $this->drawn());

        foreach ([self::SECTION_ONE, self::SECTION_TWO, 'Mango', 'Quimby', 'Ana Reyes', 'Dela Cruz', 'Another title'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $summary);
        }
    }

    // A tactic that flags other documents is listed apart, with its reason
    public function test_summary_names_tactics_that_flag_other_documents(): void
    {
        $summary = SystemTestReport::summary($this->runFigures(), $this->tactics(), $this->drawn());

        $this->assertStringContainsString('## Tactics that flag other documents', $summary);
        $section = substr($summary, strpos($summary, '## Tactics that flag other documents'));
        $this->assertStringContainsString('rewrite_whole_chain_with_attacker_keys', $section);
        $this->assertStringContainsString('public keys', $section);
        $this->assertStringNotContainsString('edit_title', $section);
    }

    // With no such tactic the section says so
    public function test_summary_says_when_no_tactic_flags_other_documents(): void
    {
        $summary = SystemTestReport::summary($this->runFigures(), [$this->tactic('edit_title', 1, 1)], $this->drawn());

        $this->assertStringContainsString('No tactic flagged a document other than the tampered one.', $summary);
    }

    // A run with findings starts with a clear statement and lists them
    public function test_a_run_with_findings_starts_with_not_passed(): void
    {
        $run = $this->runFigures(['findings' => ['edit_title: guard expected detected, observed not detected'], 'tactics_as_expected' => 1]);
        $summary = SystemTestReport::summary($run, $this->tactics(), $this->drawn());

        $this->assertStringStartsWith('# System test: NOT PASSED', $summary);
        $this->assertStringContainsString('edit_title: guard expected detected, observed not detected', $summary);
    }

    // A null expectation reads "undecided", the word the CSV uses
    public function test_a_null_expectation_reads_undecided(): void
    {
        $summary = SystemTestReport::summary($this->runFigures(), [$this->tactic('swap_two_log_payloads', 1, 1, ['expected_guard' => null])], $this->drawn());

        $this->assertStringContainsString('| swap_two_log_payloads | undecided | detected |', $summary);
        $this->assertStringNotContainsString('not decided', $summary);
    }

    // A note under the tactic table says what the Verified Percentage counts, so 100.00% on a detected tactic is understood
    public function test_a_note_explains_the_verified_percentage_of_a_detected_tactic(): void
    {
        $summary = SystemTestReport::summary($this->runFigures(), [$this->tactic('edit_title', 1, 1, ['verified_percentage' => 100.0])], $this->drawn());

        $tableEnd = strpos($summary, '| edit_title |');
        $note = substr($summary, $tableEnd, strpos($summary, '## Tactics that flag other documents') - $tableEnd);
        $this->assertStringContainsString('The Verified Percentage counts log entries whose hash, link or signature fails', $note);
        $this->assertStringContainsString('document row, the seals or a deleted entry', $note);
        $this->assertStringContainsString('(live state, chain seal, entry seal, checkpoint)', $note);
        $this->assertStringContainsString('a tactic can be detected at 100.00%', $note);
    }
}
