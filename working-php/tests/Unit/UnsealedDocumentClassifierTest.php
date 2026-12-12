<?php

namespace Tests\Unit;

use App\Modules\Integrity\UnsealedDocumentClassifier as Classifier;
use PHPUnit\Framework\TestCase;

/**
 * The classifier sorts documents with missing seals by their evidence: only wholly unsealed chains from before the
 * database was sealed, with no unexplained rollback, may be sealed in bulk.
 */
class UnsealedDocumentClassifierTest extends TestCase
{
    // The database was recorded as sealed at 12:00 Manila time
    private const CUTOFF = '2026-11-18T12:00:00+08:00';

    /**
     * A wholly unsealed document (id 7) with two entries dated before the cutoff.
     */
    private function oldUnsealed(): array
    {
        return [
            ['id' => 7, 'chain_seal' => null],
            [
                ['hash' => 'h1', 'seal' => null, 'created_at' => '2026-11-18 11:00:00'],
                ['hash' => 'h2', 'seal' => null, 'created_at' => '2026-11-18 11:59:59'],
            ],
        ];
    }

    /**
     * A context with the given overrides.
     */
    private function context(array $overrides = []): array
    {
        return array_merge(['audit_verified' => true, 'cutoff' => self::CUTOFF, 'checkpoint' => null, 'restored_after_checkpoint' => false], $overrides);
    }

    /**
     * Classify the given document with the given chain problem and context.
     */
    private function group(array $documentAndLogs, ?string $problem = null, array $context = []): array
    {
        return Classifier::classify($documentAndLogs[0], $documentAndLogs[1], $problem, $this->context($context));
    }

    /**
     * Rule 1: a chain that does not verify is refused with its problem as the reason.
     */
    public function test_chain_problem_is_refused(): void
    {
        $this->assertSame(['group' => Classifier::REFUSED, 'reason' => 'live state differs'], $this->group($this->oldUnsealed(), 'live state differs'));
    }

    /**
     * Rule 2: an audit log that does not verify sends everything to review.
     */
    public function test_unverified_audit_log_is_review(): void
    {
        $this->assertSame(['group' => Classifier::REVIEW, 'reason' => 'the system audit log does not verify'], $this->group($this->oldUnsealed(), null, ['audit_verified' => false]));
    }

    /**
     * Rule 3: a chain with some seals present is partly sealed and goes to review (entry seal or chain seal).
     */
    public function test_partly_sealed_is_review(): void
    {
        [$document, $logs] = $this->oldUnsealed();
        $logs[0]['seal'] = str_repeat('a', 64);
        $this->assertSame(['group' => Classifier::REVIEW, 'reason' => 'partly sealed: a seal may have been removed'], $this->group([$document, $logs]));

        [$document, $logs] = $this->oldUnsealed();
        $document['chain_seal'] = str_repeat('b', 64);
        $this->assertSame(Classifier::REVIEW, $this->group([$document, $logs])['group']);
    }

    /**
     * Rule 4: an entry dated at or after the cutoff goes to review.
     */
    public function test_entry_at_or_after_the_cutoff_is_review(): void
    {
        [$document, $logs] = $this->oldUnsealed();
        $logs[1]['created_at'] = '2026-11-18 12:00:00';
        $this->assertSame(['group' => Classifier::REVIEW, 'reason' => 'an unsealed entry is dated after the database was sealed'], $this->group([$document, $logs]));
    }

    /**
     * Rule 5: a head behind the newest checkpoint with no restore since goes to review.
     */
    public function test_rollback_without_restore_is_review(): void
    {
        $checkpoint = ['created_at' => '2026-11-19 08:00:00', 'heads' => ['7' => 'h3-deleted']];
        $this->assertSame(
            ['group' => Classifier::REVIEW, 'reason' => 'its chain is behind the newest checkpoint with no restore since'],
            $this->group($this->oldUnsealed(), null, ['checkpoint' => $checkpoint])
        );
    }

    /**
     * Rule 5 exception: a restore after the checkpoint explains the rollback.
     */
    public function test_rollback_after_a_restore_is_expected(): void
    {
        $checkpoint = ['created_at' => '2026-11-19 08:00:00', 'heads' => ['7' => 'h3-deleted']];
        $this->assertSame(Classifier::EXPECTED, $this->group($this->oldUnsealed(), null, ['checkpoint' => $checkpoint, 'restored_after_checkpoint' => true])['group']);
    }

    /**
     * Rule 6: a head equal to the checkpoint's head is expected with the checkpoint's backing.
     */
    public function test_head_matching_the_checkpoint_is_expected_checkpoint(): void
    {
        $checkpoint = ['created_at' => '2026-11-19 08:00:00', 'heads' => ['7' => 'h2']];
        $this->assertSame(['group' => Classifier::EXPECTED_CHECKPOINT, 'reason' => 'matches the newest checkpoint'], $this->group($this->oldUnsealed(), null, ['checkpoint' => $checkpoint]));
    }

    /**
     * A checkpoint head that is still in the chain (the chain grew since) is no rollback.
     */
    public function test_chain_that_grew_since_the_checkpoint_is_expected(): void
    {
        $checkpoint = ['created_at' => '2026-11-19 08:00:00', 'heads' => ['7' => 'h1']];
        $this->assertSame(Classifier::EXPECTED, $this->group($this->oldUnsealed(), null, ['checkpoint' => $checkpoint])['group']);
    }

    /**
     * Rule 7: a wholly unsealed chain from before the cutoff and absent from the checkpoint is expected.
     */
    public function test_old_unsealed_document_is_expected(): void
    {
        $checkpoint = ['created_at' => '2026-11-19 08:00:00', 'heads' => ['8' => 'x']];
        $this->assertSame(['group' => Classifier::EXPECTED, 'reason' => 'unsealed data from before sealing'], $this->group($this->oldUnsealed(), null, ['checkpoint' => $checkpoint]));
    }

    /**
     * Without a cutoff (database never sealed) any wholly unsealed verifying chain is expected.
     */
    public function test_no_cutoff_is_expected(): void
    {
        [$document, $logs] = $this->oldUnsealed();
        $logs[1]['created_at'] = '2030-01-01 00:00:00';
        $this->assertSame(Classifier::EXPECTED, $this->group([$document, $logs], null, ['cutoff' => null])['group']);
    }

    /**
     * Only documents with entries and a missing seal need classifying.
     */
    public function test_needs_classification(): void
    {
        [$document, $logs] = $this->oldUnsealed();
        $this->assertTrue(Classifier::needsClassification($document, $logs));
        $this->assertFalse(Classifier::needsClassification($document, []));

        $sealedLogs = array_map(fn ($log) => ['seal' => str_repeat('c', 64)] + $log, $logs);
        $this->assertFalse(Classifier::needsClassification(['chain_seal' => str_repeat('d', 64)] + $document, $sealedLogs));
        $this->assertTrue(Classifier::needsClassification($document, $sealedLogs));
    }

    /**
     * The groups that may be sealed in bulk.
     */
    public function test_sealable_groups(): void
    {
        $this->assertSame([Classifier::EXPECTED, Classifier::EXPECTED_CHECKPOINT], Classifier::SEALABLE);
    }

    /**
     * A sealing or restore record without a usable time cannot be trusted, so the context fails closed (review).
     */
    public function test_record_without_a_time_fails_closed(): void
    {
        $ok = ['verified' => true, 'found' => true, 'ts' => self::CUTOFF];
        $none = ['verified' => true, 'ts' => null];

        $this->assertTrue(Classifier::contextFrom($ok, $none, null)['audit_verified']);
        $this->assertSame(self::CUTOFF, Classifier::contextFrom($ok, $none, null)['cutoff']);
        $this->assertTrue(Classifier::contextFrom(['verified' => true, 'found' => false, 'ts' => null], $none, null)['audit_verified']);
        $this->assertFalse(Classifier::contextFrom(['found' => true, 'ts' => null] + $ok, $none, null)['audit_verified']);
        $this->assertFalse(Classifier::contextFrom(['ts' => ''] + $ok, $none, null)['audit_verified']);
        $this->assertFalse(Classifier::contextFrom(['ts' => 'not a time'] + $ok, $none, null)['audit_verified']);
        $this->assertFalse(Classifier::contextFrom($ok, ['verified' => true, 'ts' => ''], null)['audit_verified']);
    }

    /**
     * A restore newer than the checkpoint is recognised; an older one is not.
     */
    public function test_context_compares_restore_and_checkpoint_times(): void
    {
        $sealed = ['verified' => true, 'found' => false, 'ts' => null];
        $checkpoint = ['created_at' => '2026-11-19 08:00:00', 'heads' => []];

        $this->assertTrue(Classifier::contextFrom($sealed, ['verified' => true, 'ts' => '2026-11-19T08:00:01+08:00'], $checkpoint)['restored_after_checkpoint']);
        $this->assertFalse(Classifier::contextFrom($sealed, ['verified' => true, 'ts' => '2026-11-19T07:59:59+08:00'], $checkpoint)['restored_after_checkpoint']);
        $this->assertFalse(Classifier::contextFrom($sealed, ['verified' => true, 'ts' => null], $checkpoint)['restored_after_checkpoint']);
    }
}
