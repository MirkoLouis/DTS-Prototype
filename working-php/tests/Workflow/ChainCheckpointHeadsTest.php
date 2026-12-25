<?php

namespace Tests\Workflow;

use App\Modules\System\SystemAuditService;
use App\Modules\Integrity\HashChainService;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\ChainHeadJournal;
use App\Common\Database\Database;
use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * ChainCheckpointJob::latestIntactHeads() gives the newest checkpoint's heads only when the file still verifies.
 */
class ChainCheckpointHeadsTest extends TestCase
{
    /**
     * Start without checkpoints.
     */
    protected function setUp(): void
    {
        parent::setUp();
        foreach (glob(ChainCheckpointJob::directory() . '/*') ?: [] as $file) {
            unlink($file);
        }
    }

    /**
     * The heads written by create() come back with the checkpoint time.
     */
    public function test_returns_the_heads_of_the_newest_checkpoint(): void
    {
        $document = Fixtures::submit();
        $path = (new ChainCheckpointJob())->create();
        $written = json_decode((string) file_get_contents($path), true);

        $heads = (new ChainCheckpointJob())->latestIntactHeads();

        $this->assertSame(['created_at' => $written['created_at'], 'heads' => $written['heads']], $heads);
        $this->assertArrayHasKey((string) $document['id'], $heads['heads']);
    }

    /**
     * Without any checkpoint there is nothing to compare against.
     */
    public function test_null_without_a_checkpoint(): void
    {
        $this->assertNull((new ChainCheckpointJob())->latestIntactHeads());
    }

    /**
     * An edited checkpoint file is not trusted.
     */
    public function test_null_when_the_newest_checkpoint_was_edited(): void
    {
        Fixtures::submit();
        $path = (new ChainCheckpointJob())->create();
        $checkpoint = json_decode((string) file_get_contents($path), true);
        $checkpoint['root'] = str_repeat('0', 64);
        file_put_contents($path, json_encode($checkpoint));

        $this->assertNull((new ChainCheckpointJob())->latestIntactHeads());
    }

    /**
     * Put a document back to an earlier state with SQL: its old row, with the seal that was valid then, and none of the later entries.
     */
    private function rollBack(array $oldRow): void
    {
        $db = Database::getInstance();
        $db->query('DELETE FROM document_logs WHERE document_id = :id AND id > :last', [':id' => $oldRow['id'], ':last' => $oldRow['last_log']]);
        $db->query(
            'UPDATE documents SET status = :s, current_step = :st, current_department_id = :d, finalized_route = :r, version = :v, chain_seal = :c WHERE id = :id',
            [':s' => $oldRow['status'], ':st' => $oldRow['current_step'], ':d' => $oldRow['current_department_id'], ':r' => $oldRow['finalized_route'], ':v' => $oldRow['version'], ':c' => $oldRow['chain_seal'], ':id' => $oldRow['id']]
        );
    }

    /**
     * A document's row with the id of its newest entry.
     */
    private function row(int $id): array
    {
        return Database::getInstance()->query('SELECT d.*, (SELECT MAX(l.id) FROM document_logs l WHERE l.document_id = d.id) AS last_log FROM documents d WHERE d.id = :id', [':id' => $id])->fetch();
    }

    /**
     * A rollback of entries no checkpoint has seen is found through the journal, although every seal verifies.
     */
    public function test_a_rollback_between_checkpoints_is_reported(): void
    {
        $document = Fixtures::submit();
        (new ChainCheckpointJob())->create();
        $old = $this->row($document['id']);
        Fixtures::advanceTo($document['id'], 'processing');
        $this->assertSame(0, (new ChainCheckpointJob())->verifyLatest()['missing_heads']);

        $this->rollBack($old);

        $this->assertTrue(ChainSealService::documentSealIsValid($this->row($document['id'])));
        $this->assertSame([$document['id']], (new ChainCheckpointJob())->verifyLatest()['missing_document_ids']);
    }

    /**
     * A missing head stays reported after later checkpoints and is recorded in the system audit log.
     */
    public function test_a_missing_head_survives_the_next_checkpoints(): void
    {
        $document = Fixtures::submit();
        $other = Fixtures::submit();
        (new ChainCheckpointJob())->create();
        Database::getInstance()->query('DELETE FROM document_logs WHERE document_id = :id', [':id' => $document['id']]);
        Database::getInstance()->query('DELETE FROM documents WHERE id = :id', [':id' => $document['id']]);

        foreach ([1, 2] as $day) {
            sleep(1);
            (new ChainCheckpointJob())->create();
            $this->assertSame([$document['id']], (new ChainCheckpointJob())->verifyLatest()['missing_document_ids'], "checkpoint {$day}");
        }
        $this->assertTrue(SystemAuditService::lookup(ChainCheckpointJob::MISSING_EVENT, ['documents' => 1])['found']);

        // Until an administrator accepts it
        sleep(1);
        (new ChainCheckpointJob())->create(true);
        $this->assertSame(0, (new ChainCheckpointJob())->verifyLatest()['missing_heads']);
        $this->assertArrayHasKey((string) $other['id'], (new ChainCheckpointJob())->latestIntactHeads()['heads']);
    }

    /**
     * Entries written while an older one is missing are remembered too: swapping them for the missing ones is reported.
     */
    public function test_entries_written_while_one_is_missing_stay_on_record(): void
    {
        $db = Database::getInstance();
        $document = Fixtures::submit();
        $old = $this->row($document['id']);
        Fixtures::advanceTo($document['id'], 'processing');
        $first = $db->query('SELECT * FROM document_logs WHERE document_id = :id AND id > :last ORDER BY id', [':id' => $document['id'], ':last' => $old['last_log']])->fetchAll();
        (new ChainCheckpointJob())->create();

        // Rolled back, then the document moves on with other entries, which the next checkpoint sees
        $this->rollBack($old);
        sleep(1);
        Fixtures::advanceTo($document['id'], 'processing');
        (new ChainCheckpointJob())->create();
        $this->assertSame([$document['id']], (new ChainCheckpointJob())->verifyLatest()['missing_document_ids']);

        // The first entries come back in place of the later ones
        $this->rollBack($old);
        foreach ($first as $log) {
            unset($log['action_category']); // generated column
            $db->query('INSERT INTO document_logs (' . implode(', ', array_keys($log)) . ') VALUES (' . implode(', ', array_fill(0, count($log), '?')) . ')', array_values($log));
        }

        $this->assertSame([$document['id']], (new ChainCheckpointJob())->verifyLatest()['missing_document_ids']);
    }

    /**
     * A checkpoint empties the journal and covers what it held.
     */
    public function test_a_checkpoint_replaces_the_journal(): void
    {
        $document = Fixtures::submit();
        $this->assertCount(1, ChainHeadJournal::read()['entries']);

        (new ChainCheckpointJob())->create();

        $this->assertSame([], ChainHeadJournal::read()['entries']);
        $this->assertArrayHasKey((string) $document['id'], (new ChainCheckpointJob())->latestIntactHeads()['heads']);
    }

    /**
     * An entry whose transaction was rolled back never reaches the journal.
     */
    public function test_a_rolled_back_entry_is_not_journaled(): void
    {
        $document = Fixtures::submit();
        $connection = Database::getInstance()->getConnection();
        $connection->beginTransaction();
        HashChainService::createLog($document['id'], null, 'Submitted', 'rolled back', $this->row($document['id']));
        $connection->rollBack();

        ChainHeadJournal::flush();

        $this->assertCount(1, ChainHeadJournal::read()['entries']);
    }

    /**
     * Heads that disappeared through a restore are not carried into the next checkpoint.
     */
    public function test_a_restore_explains_missing_heads(): void
    {
        $document = Fixtures::submit();
        (new ChainCheckpointJob())->create();
        Database::getInstance()->query('DELETE FROM document_logs WHERE document_id = :id', [':id' => $document['id']]);
        SystemAuditService::record('backup_restored', ['file' => 'example.zip']);

        sleep(1);
        (new ChainCheckpointJob())->create();

        $this->assertSame(0, (new ChainCheckpointJob())->verifyLatest()['missing_heads']);
    }

    /**
     * When the newest checkpoint was altered, the one before it is used and the alteration is recorded.
     */
    public function test_an_altered_checkpoint_does_not_hide_a_deletion(): void
    {
        $document = Fixtures::submit();
        (new ChainCheckpointJob())->create();
        sleep(1);
        $newest = (new ChainCheckpointJob())->create();
        file_put_contents($newest, '{}');
        Database::getInstance()->query('DELETE FROM document_logs WHERE document_id = :id', [':id' => $document['id']]);

        sleep(1);
        (new ChainCheckpointJob())->create();

        $this->assertSame([$document['id']], (new ChainCheckpointJob())->verifyLatest()['missing_document_ids']);
        $this->assertTrue(SystemAuditService::lookup(ChainCheckpointJob::ALTERED_EVENT, ['file' => basename($newest)])['found']);
    }

    /**
     * Every missing entry stays on record, not only one per document: bringing one back does not clear the report.
     */
    public function test_every_missing_entry_stays_on_record(): void
    {
        $db = Database::getInstance();
        $document = Fixtures::submit();
        (new ChainCheckpointJob())->create();
        $old = $this->row($document['id']);
        Fixtures::advanceTo($document['id'], 'processing');
        $lost = $db->query('SELECT id, document_id, user_id, action, remarks, previous_hash, hash, signature, seal, document_state_hash, document_snapshot, created_at FROM document_logs WHERE document_id = :id AND id > :last ORDER BY id', [':id' => $document['id'], ':last' => $old['last_log']])->fetchAll();
        $this->assertCount(2, $lost);
        $this->rollBack($old);

        sleep(1);
        (new ChainCheckpointJob())->create();
        $this->assertCount(2, ChainHeadJournal::read()['entries']);

        // One of the two comes back, whichever it is: the other is still reported
        foreach ($lost as $entry) {
            $columns = array_keys($entry);
            $db->query('INSERT INTO document_logs (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')', array_values($entry));
            sleep(1);
            (new ChainCheckpointJob())->create();
            $expected = $entry === end($lost) ? 0 : 1;
            $this->assertSame($expected, (new ChainCheckpointJob())->verifyLatest()['missing_heads']);
        }
        $this->assertSame([], ChainHeadJournal::read()['entries']);
    }

    /**
     * A line cut off by a full disk does not swallow the next entry.
     */
    public function test_an_entry_after_a_cut_off_line_is_kept(): void
    {
        file_put_contents(ChainHeadJournal::path(), '{"ts":');

        $document = Fixtures::submit();

        $this->assertSame([$document['id']], array_column(ChainHeadJournal::read()['entries'], 'document_id'));
    }

    /**
     * Two creations never overlap: the second waits for the checkpoint lock.
     */
    public function test_creation_holds_the_checkpoint_lock(): void
    {
        Fixtures::submit();
        (new ChainCheckpointJob())->create();
        $lock = fopen(ChainCheckpointJob::directory() . '/.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB), 'The lock is free after a creation.');

        // Another process tries while the lock is held here: it is still waiting when it is looked at
        $code = 'define("BASE_PATH", ' . var_export(BASE_PATH, true) . '); require BASE_PATH . "/vendor/autoload.php"; (new ' . ChainCheckpointJob::class . '())->create();';
        $process = proc_open([PHP_BINARY, '-r', $code], [], $pipes, BASE_PATH, array_merge(getenv(), ['APP_ENV' => 'testing']));
        sleep(2);
        $this->assertTrue(proc_get_status($process)['running'], 'The creation did not wait for the lock.');
        flock($lock, LOCK_UN);
        for ($i = 0; $i < 50 && ($status = proc_get_status($process))['running']; $i++) {
            usleep(100000);
        }
        $this->assertSame(0, $status['exitcode']);
    }

    /**
     * The command line names every document it would accept, also beyond the 1,000 the stored results hold.
     */
    public function test_the_script_lists_every_missing_document(): void
    {
        $lines = '';
        for ($id = 1; $id <= 1001; $id++) {
            $lines .= json_encode(['ts' => date('c'), 'document_id' => $id, 'hash' => str_repeat('a', 64)]) . "\n";
        }
        file_put_contents(ChainHeadJournal::path(), $lines);
        $this->assertCount(1000, (new ChainCheckpointJob())->verifyLatest()['missing_document_ids']);

        $this->assertSame(range(1, 1001), $this->idsListedByTheScript());
    }

    /**
     * When the newest checkpoint was altered, the command line lists what it takes from the older intact one, and accepts the same.
     */
    public function test_the_script_lists_what_an_older_checkpoint_recorded(): void
    {
        $document = Fixtures::submit();
        (new ChainCheckpointJob())->create();
        Database::getInstance()->query('DELETE FROM document_logs WHERE document_id = :id', [':id' => $document['id']]);
        $altered = ChainCheckpointJob::directory() . '/checkpoint-2099-01-01_000000.json';
        file_put_contents($altered, '{}');

        $this->assertSame([$document['id']], $this->idsListedByTheScript());
        $this->assertSame([$document['id']], $this->idsListedByTheScript('--accept-missing'));

        // Accepted: with the altered file out of the way, the new checkpoint has nothing missing
        unlink($altered);
        $this->assertSame([], $this->idsListedByTheScript());
    }

    /**
     * Run scripts/create-checkpoint.php and return the document ids it prints.
     */
    private function idsListedByTheScript(string ...$arguments): array
    {
        $process = proc_open([PHP_BINARY, BASE_PATH . '/scripts/create-checkpoint.php', ...$arguments], [1 => ['pipe', 'w']], $pipes, BASE_PATH, array_merge(getenv(), ['APP_ENV' => 'testing']));
        $output = (string) stream_get_contents($pipes[1]);
        $this->assertSame(0, proc_close($process), $output);

        return preg_match('/ids: ([\d, ]+)/', $output, $match) === 1 ? array_map('intval', explode(', ', trim($match[1]))) : [];
    }
}
