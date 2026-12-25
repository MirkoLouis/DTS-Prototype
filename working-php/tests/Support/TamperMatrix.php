<?php

namespace Tests\Support;

use PDO;

/**
 * The tamper tactics with the result each detection layer must give; read by the tamper-injection test and the system test.
 */
final class TamperMatrix
{
    /**
     * tactic => [tactic, layer, expected_guard, expected_audit, write_checkpoint]
     *
     * @return array<string, array{0: string, 1: string, 2: ?bool, 3: ?bool, 4: bool}>
     */
    public static function tactics(): array
    {
        $rows = [
            ['edit_title', 'documents', true, true, true],
            ['edit_guest_email', 'documents', true, true, true],
            ['edit_finalized_route_skip_department', 'documents', true, true, true],
            ['corrupt_script', 'documents', true, true, true],
            // The chain seal covers the fields the state hash does not (S10): both layers catch these now
            ['edit_status_only', 'documents', true, true, true],
            ['edit_current_step', 'documents', true, true, true],
            ['edit_current_department_id', 'documents', true, true, true],
            ['edit_decline_reason', 'documents', true, true, true],
            // The release date feeds turnaround times; the v2 chain seal covers it (2.7.15)
            ['edit_released_at', 'documents', true, true, true],
            // The entry seal covers the stored snapshot, and the sealing script never re-seals an entry whose seal was removed
            ['edit_newest_snapshot_field', 'document_logs', true, true, true],
            ['null_newest_entry_seal_then_run_sealing_script', 'document_logs', true, true, true],
            // The pre-action check verifies every entry, not only the newest one's seal (2.7.26)
            ['edit_log_remarks', 'document_logs', true, true, true],
            ['edit_log_action', 'document_logs', true, true, true],
            ['edit_log_created_at', 'document_logs', true, true, true],
            ['edit_log_user_id', 'document_logs', true, true, true],
            ['edit_newest_log_state_hash', 'document_logs', true, true, true],
            ['delete_middle_log', 'document_logs', true, true, true],
            ['swap_two_log_payloads', 'document_logs', null, true, true],
            // Deleting the newest entry changes the chain head and the entry count, which the chain seal binds (S10),
            // so it is caught even when no checkpoint was written first
            ['delete_tail_log_after_checkpoint', 'document_logs', true, true, true],
            ['delete_tail_log_without_checkpoint', 'document_logs', true, true, false],
            ['append_forged_log_recomputed_hash_bad_signature', 'documents+document_logs', true, true, true],
            // Entries written without the integrity key carry no valid entry seal (S10): caught although hash, state hash and signature are valid
            ['append_log_signed_with_injected_attacker_key', 'documents+document_logs+user_public_key_histories', true, true, true],
            ['append_log_without_key_null_seal', 'documents+document_logs+user_public_key_histories', true, true, true],
            ['append_log_without_key_wrong_seal', 'documents+document_logs+user_public_key_histories', true, true, true],
            ['rewrite_whole_chain_with_attacker_keys', 'documents+document_logs+user_public_key_histories', true, true, true],
            // Privileged insider who HAS the integrity key and recomputes the seals: the seals cannot detect this.
            // Only a checkpoint held off the machine remembers a deleted entry (see the dedicated tests below).
            ['insider_with_key_edit_status_and_reseal', 'documents', false, false, true],
            ['insider_with_key_delete_tail_log_and_reseal', 'document_logs', false, true, true],
        ];

        // Key each data set by its tactic name for readable PHPUnit output
        return array_combine(array_column($rows, 0), $rows);
    }

    /**
     * The tactics that need no integrity key: every row except the insider that holds it.
     */
    public static function withoutKeyHolder(): array
    {
        return array_filter(self::tactics(), fn (string $tactic) => !str_starts_with($tactic, 'insider_with_key_'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The audit channels that must report the tactic, besides any other; read by the findings of the system test.
     *
     * The forged entry has a recomputed hash, and the seals flag it too, so they would still catch it if signature
     * checking were broken. Only the log entry channel shows that the signature itself was checked.
     *
     * @return list<string>
     */
    public static function requiredChannels(string $tactic): array
    {
        return $tactic === 'append_forged_log_recomputed_hash_bad_signature' ? ['log_entry'] : [];
    }

    /**
     * The fewest route steps a document needs for the tactic to apply.
     */
    public static function minimumSteps(string $tactic): int
    {
        return $tactic === 'edit_finalized_route_skip_department' ? 2 : 1;
    }

    /**
     * Apply one tactic to a document with raw PDO.
     */
    public static function apply(string $tactic, PDO $pdo, int $documentId): void
    {
        Tamper::{self::method($tactic)}($pdo, $documentId);
    }

    // Matrix tactic name (snake_case) to Tamper method name (camelCase); both tail deletions share one method
    private static function method(string $tactic): string
    {
        if (str_starts_with($tactic, 'delete_tail_log')) {
            return 'deleteTailLog';
        }

        return lcfirst(str_replace('_', '', ucwords($tactic, '_')));
    }
}
