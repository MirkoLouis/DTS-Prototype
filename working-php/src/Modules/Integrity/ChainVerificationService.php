<?php

namespace App\Modules\Integrity;

use App\Modules\Documents\DocumentWorkflowService;

/**
 * Part of the Trust Builder: verification of log entries and whole chains (block hash, link, Ed25519 signature, snapshot against state hash,
 * live row against the newest state hash). Shared by the integrity check, recovery (unfreeze, auto-resolve),
 * the pre-action check and the sealing script, so the rules exist once.
 */
class ChainVerificationService
{
    // Action of the automatic freeze: it keeps the last valid state hash while its snapshot is the tampered row
    private const AUTO_FREEZE_ACTION = 'System Auto-Freeze';

    // Action of an administrator's freeze
    private const ADMIN_FREEZE_ACTION = 'ADMIN: Document frozen.';

    /**
     * Check one entry against the hash of the entry before it.
     *
     * @return array{hash: bool, link: bool, signature: bool} the block hash recomputed from the expected parent matches the stored one,
     *         the stored previous_hash is that parent, and the signature verifies for the signer's key valid at that time
     */
    public static function checkEntry(array $log, string $expectedPreviousHash): array
    {
        $userId = $log['user_id'] !== null ? (int) $log['user_id'] : null;
        $epoch = HashChainService::logTimestamp($log['created_at']);
        $remarks = (string) ($log['remarks'] ?? '');
        $stateHash = (string) $log['document_state_hash'];

        // The block hash is re-derived from the expected parent, not from the stored previous_hash
        $recalculated = HashChainService::chainHash((int) $log['document_id'], $userId, $log['action'], $epoch, $expectedPreviousHash, $stateHash, $remarks, (string) $log['signature']);

        // The signature covers the full signed message
        $message = HashChainService::signedMessage((int) $log['document_id'], $log['action'], $epoch, $expectedPreviousHash, $stateHash, $remarks);

        return [
            'hash' => hash_equals((string) $log['hash'], $recalculated),
            'link' => hash_equals($expectedPreviousHash, (string) $log['previous_hash']),
            'signature' => DigitalSignatureService::verifySignature($userId, $log['created_at'], $message, $log['signature'])['valid'],
        ];
    }

    /**
     * Whether a stored snapshot decodes and hashes to the recorded state hash (with the JSON spacing tolerance of liveStateMatches).
     */
    public static function snapshotMatchesStateHash(?string $snapshotText, ?string $recordedStateHash): bool
    {
        if ($snapshotText === null || $recordedStateHash === null) {
            return false;
        }
        $snapshot = json_decode($snapshotText, true);

        return is_array($snapshot) && self::liveStateMatches($snapshot, $recordedStateHash);
    }

    /**
     * Whether a document row (or snapshot) has the sealed state hash, tolerating harmless JSON spacing in finalized_route.
     */
    public static function liveStateMatches(array $document, string $sealedStateHash): bool
    {
        if (hash_equals($sealedStateHash, HashChainService::calculateStateHash($document))) {
            return true;
        }

        // Attempt a fallback JSON re-encoding to handle minor spacing differences between raw PDO and ORM outputs before declaring tampering
        if (!isset($document['finalized_route']) || !is_string($document['finalized_route'])) {
            return false;
        }
        $decoded = json_decode($document['finalized_route'], true);
        if ($decoded === null) {
            return false;
        }
        $alternative = $document;
        $alternative['finalized_route'] = json_encode($decoded);

        return hash_equals($sealedStateHash, HashChainService::calculateStateHash($alternative));
    }

    /**
     * Verify a whole chain from genesis: every block hash, link and signature, the snapshot of each entry against
     * its state hash, and the live row against the newest entry's state hash and the workflow state the entries leave behind.
     *
     * @param array $document the full live row
     * @param array $logs every log row of the document in id order
     * @param bool $checkSeals also require every entry seal that is present to verify (not wanted after a key rotation)
     * @return string|null the first problem found, or null when the chain verifies completely
     */
    public static function verifyChain(array $document, array $logs, bool $checkSeals): ?string
    {
        $problem = self::entriesProblem($logs, $checkSeals);
        if ($problem !== null) {
            return $problem;
        }

        // The live row must still match what the newest entry sealed
        $newest = end($logs);
        if ($newest !== false && !self::liveStateMatches($document, (string) $newest['document_state_hash'])) {
            return "the document's content does not match the state hash of its newest entry";
        }

        return self::workflowProblem($document, $logs);
    }

    /**
     * The first problem in the entries themselves (see verifyChain), or null; the live row is not looked at.
     *
     * @param bool $requireSeals also report an entry without a seal (on a document that is already sealed)
     */
    public static function entriesProblem(array $logs, bool $checkSeals, bool $requireSeals = false, bool $checkSignatures = true): ?string
    {
        $expectedPrevious = HashChainService::GENESIS_HASH;
        foreach ($logs as $log) {
            $checks = self::checkEntry($log, $expectedPrevious);
            if (!$checks['hash']) {
                return "block hash of entry {$log['id']} does not match its content";
            }
            if (!$checks['link']) {
                return "entry {$log['id']} is not linked to the entry before it";
            }
            if ($checkSignatures && !$checks['signature']) {
                return "entry {$log['id']} has an invalid signature";
            }

            // The automatic freeze's snapshot is the tampered row on purpose; a missing snapshot cannot be checked
            $isAutoFreeze = $log['user_id'] === null && $log['action'] === self::AUTO_FREEZE_ACTION;
            $snapshotCheckable = !$isAutoFreeze && $log['document_snapshot'] !== null;
            if ($snapshotCheckable && !self::snapshotMatchesStateHash($log['document_snapshot'], $log['document_state_hash'])) {
                return "the snapshot of entry {$log['id']} does not match its state hash";
            }
            if ($requireSeals && ((string) ($log['seal'] ?? '')) === '') {
                return "entry {$log['id']} has no seal";
            }
            if ($checkSeals && ((string) ($log['seal'] ?? '')) !== '' && !ChainSealService::entrySealIsValid($log)) {
                return "entry {$log['id']} has an invalid seal";
            }
            $expectedPrevious = $log['hash'];
        }

        return null;
    }

    /**
     * Whether the entries verify in every way but a signature. The seals prove the application wrote them, so the fault is
     * in a signing key and not in the document.
     */
    public static function onlySignaturesFail(array $logs): bool
    {
        return self::entriesProblem($logs, true, true, false) === null && self::entriesProblem($logs, true, true) !== null;
    }

    /**
     * The submission and decline dates a document should have according to its signed entries.
     *
     * A live date within a minute of the entry's time is right and returned as it is (the row and its entry are written one
     * after the other). Without a submission entry the submission date cannot be judged and is returned as it is too.
     *
     * @return array{created_at: ?string, declined_at: ?string}
     */
    public static function signedDates(array $document, array $logs): array
    {
        $submitted = $logs !== [] && $logs[0]['action'] === 'Submitted' ? $logs[0]['created_at'] : $document['created_at'];
        $declines = array_column(array_filter($logs, fn ($log) => $log['action'] === 'Document Declined'), 'created_at');

        return [
            'created_at' => self::sameMinute($document['created_at'], $submitted) ? $document['created_at'] : $submitted,
            'declined_at' => self::sameMinute($document['declined_at'], end($declines) ?: null) ? $document['declined_at'] : (end($declines) ?: null),
        ];
    }

    /**
     * Whether the live submission and decline dates agree with the signed entries.
     */
    public static function datesMatch(array $document, array $logs): bool
    {
        return self::signedDates($document, $logs) === ['created_at' => $document['created_at'], 'declined_at' => $document['declined_at']];
    }

    /**
     * Whether two database times are at most a minute apart (two missing ones are equal).
     */
    private static function sameMinute(?string $first, ?string $second): bool
    {
        if ($first === null || $second === null) {
            return $first === $second;
        }

        return abs(HashChainService::logTimestamp($first) - HashChainService::logTimestamp($second)) <= 60;
    }

    /**
     * How the live workflow fields differ from what the log entries leave behind, or null when they agree.
     *
     * The status follows from the signed actions, so it is checked even when every seal is gone. Step, holder, decline reason
     * and release are compared with the newest regular entry's snapshot, for the fields it holds (seeded and imported
     * snapshots hold none of them).
     */
    private static function workflowProblem(array $document, array $logs): ?string
    {
        // ADMIN actions and the automatic freeze are not workflow steps
        $regular = array_filter($logs, fn ($log) => !str_starts_with($log['action'], 'ADMIN:') && $log['action'] !== self::AUTO_FREEZE_ACTION);
        if ($regular === []) {
            return null;
        }
        $newestRegular = end($regular);
        $newestAction = end($logs)['action'];
        try {
            $expected = in_array($newestAction, [self::AUTO_FREEZE_ACTION, self::ADMIN_FREEZE_ACTION], true)
                ? 'frozen'
                : DocumentWorkflowService::statusForAction($newestRegular['action']);
        } catch (\Exception $e) {
            return "the status after entry {$newestRegular['id']} cannot be told from its action";
        }
        if ($document['status'] !== $expected) {
            return "the document's status is {$document['status']}, but its entries leave it {$expected}";
        }

        $snapshot = json_decode((string) $newestRegular['document_snapshot'], true) ?: [];
        foreach (['current_step', 'current_department_id', 'decline_reason', 'released_by_user_id', 'released_at'] as $field) {
            if (array_key_exists($field, $snapshot) && (string) $snapshot[$field] !== (string) $document[$field]) {
                return "the document's {$field} does not match the snapshot of entry {$newestRegular['id']}";
            }
        }

        return null;
    }
}
