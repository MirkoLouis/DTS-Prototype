<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\TamperFindings;
use Tests\Support\TamperMatrix;

/**
 * The findings of one tamper tactic, from made-up observations.
 */
class TamperFindingsTest extends TestCase
{
    // An observation that matches every expectation
    private function observation(array $changes = []): array
    {
        return array_merge([
            'expected_guard' => true, 'detected_guard' => true, 'expected_audit' => true, 'detected_audit' => true,
            'channels' => ['log_entry'], 'expected_channels' => [], 'freeze_entry_valid' => true, 'row_changed' => false, 'entries_changed' => false,
            'flagged' => [7], 'expected_flagged' => [7],
        ], $changes);
    }

    // A tactic that behaves as expected has no finding
    public function test_a_tactic_as_expected_has_no_finding(): void
    {
        $this->assertSame([], TamperFindings::evaluate($this->observation()));
    }

    // A missed pre-action detection is a finding
    public function test_guard_differing_from_a_non_null_expectation(): void
    {
        $findings = TamperFindings::evaluate($this->observation(['detected_guard' => false]));

        $this->assertSame(['guard expected detected, observed not detected'], $findings);
    }

    // A missed audit detection is a finding and names the channels
    public function test_audit_differing_from_a_non_null_expectation(): void
    {
        $findings = TamperFindings::evaluate($this->observation(['detected_audit' => false, 'channels' => []]));

        $this->assertSame(['audit expected detected, observed not detected (channels: none)'], $findings);
    }

    // A null expectation is never a finding, whatever was observed
    public function test_a_null_expectation_is_not_a_finding(): void
    {
        foreach ([true, false] as $detected) {
            $findings = TamperFindings::evaluate($this->observation([
                'expected_guard' => null, 'detected_guard' => $detected, 'freeze_entry_valid' => true,
                'expected_audit' => null, 'detected_audit' => $detected,
            ]));
            $this->assertSame([], $findings);
        }
    }

    // A detection with a null expectation still has to leave the freeze entry
    public function test_a_detection_without_a_valid_freeze_entry(): void
    {
        $findings = TamperFindings::evaluate($this->observation(['expected_guard' => null, 'freeze_entry_valid' => false]));

        $this->assertCount(1, $findings);
        $this->assertStringContainsString('System Auto-Freeze', $findings[0]);
    }

    // A check that detected nothing must not change the row or add entries, also under a null expectation
    public function test_a_check_that_changed_data_without_detecting(): void
    {
        $row = TamperFindings::evaluate($this->observation(['expected_guard' => null, 'detected_guard' => false, 'row_changed' => true]));
        $entries = TamperFindings::evaluate($this->observation(['expected_guard' => null, 'detected_guard' => false, 'entries_changed' => true]));

        $this->assertSame(['not detected before the action, but the check changed the document row'], $row);
        $this->assertSame(['not detected before the action, but the check changed the entry count'], $entries);
    }

    // The flagged documents must equal the expected set
    public function test_flagged_documents_differing_from_the_expected_set(): void
    {
        $findings = TamperFindings::evaluate($this->observation(['flagged' => [7, 9], 'expected_flagged' => [7]]));

        $this->assertSame(['flagged documents [7,9] differ from the expected [7]'], $findings);
    }

    // Every finding of one tactic is collected
    public function test_all_findings_are_collected(): void
    {
        $findings = TamperFindings::evaluate($this->observation([
            'detected_guard' => false, 'detected_audit' => false, 'row_changed' => true, 'flagged' => [],
        ]));

        $this->assertCount(4, $findings);
    }

    // A required channel that the audit did not report is a finding, also when other channels flagged the document
    public function test_a_required_channel_that_is_missing(): void
    {
        $findings = TamperFindings::evaluate($this->observation(['channels' => ['entry_seal', 'chain_seal'], 'expected_channels' => ['log_entry']]));

        $this->assertSame(['audit expected channel log_entry, observed channels: entry_seal,chain_seal'], $findings);
    }

    // Required channels that are all reported, among others, are no finding
    public function test_required_channels_that_are_reported(): void
    {
        $findings = TamperFindings::evaluate($this->observation(['channels' => ['chain_seal', 'log_entry'], 'expected_channels' => ['log_entry']]));

        $this->assertSame([], $findings);
    }

    // The matrix requires the log entry channel for the forged entry with a bad signature, and names none for other tactics
    public function test_the_matrix_requires_the_log_entry_channel_for_the_bad_signature_tactic(): void
    {
        $this->assertSame(['log_entry'], TamperMatrix::requiredChannels('append_forged_log_recomputed_hash_bad_signature'));
        $this->assertSame([], TamperMatrix::requiredChannels('edit_title'));
    }
}
