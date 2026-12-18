<?php

namespace Tests\Workflow;

use App\Common\Config\Config;
use App\Common\Database\Database;
use RuntimeException;
use Tests\Support\Fixtures;
use Tests\Support\IntegrityAudit;
use Tests\Support\TestSnapshot;
use Tests\TestCase;

/**
 * The snapshot of the test database and the .test files, and its verified restore.
 */
class TestSnapshotTest extends TestCase
{
    // Snapshots taken by the running test, discarded afterwards
    private array $snapshots = [];

    protected function tearDown(): void
    {
        foreach ($this->snapshots as $snapshot) {
            $snapshot->discard();
        }
        parent::tearDown();
    }

    // Take a snapshot that tearDown removes
    private function take(): TestSnapshot
    {
        return $this->snapshots[] = TestSnapshot::take();
    }

    // Write a file under .test, creating its folder
    private function writeTestFile(string $relative, string $content): string
    {
        $path = Config::testPath($relative);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);

        return $path;
    }

    // Single value of a query on the test database
    private function scalar(string $sql, array $params = []): mixed
    {
        return Database::getInstance()->query($sql, $params)->fetchColumn();
    }

    // Changed, deleted and added rows are back as they were
    public function test_restore_brings_back_changed_deleted_and_added_rows(): void
    {
        $db = Database::getInstance();
        $snapshot = $this->take();
        $departmentCount = $this->scalar('SELECT COUNT(*) FROM departments');
        $adminName = $this->scalar("SELECT name FROM users WHERE email = 'admin'");

        $db->query("UPDATE users SET name = 'Changed' WHERE email = 'admin'");
        $db->query("DELETE FROM user_public_key_histories WHERE user_id = :u", [':u' => $this->fx['users']['records.unit']]);
        $db->query("DELETE FROM departments WHERE name = 'Cash Unit'");
        $db->query("INSERT INTO departments (name, created_at, updated_at) VALUES ('Added Unit', NOW(), NOW())");
        $db->query('CREATE TABLE added_after_snapshot (id INT)');

        $snapshot->restore();

        $this->assertSame($adminName, $this->scalar("SELECT name FROM users WHERE email = 'admin'"));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM departments WHERE name = 'Cash Unit'"));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM departments WHERE name = 'Added Unit'"));
        $this->assertSame($departmentCount, $this->scalar('SELECT COUNT(*) FROM departments'));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_public_key_histories WHERE user_id = :u', [':u' => $this->fx['users']['records.unit']]));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'added_after_snapshot'"));
        $this->assertSame(TestSnapshot::fingerprint(), $snapshot->savedFingerprint());
    }

    // Changed and deleted files return with their content, files added later and a folder added later are removed
    public function test_restore_brings_back_checkpoints_audit_log_and_result_files(): void
    {
        $checkpoint = $this->writeTestFile('checkpoints/checkpoint-1.json', '{"heads":[1]}');
        $audit = $this->writeTestFile('logs/system-audit.log', "line one\n");
        $result = $this->writeTestFile('cache/integrity-check-result.json', '{"verified_percentage":100}');
        $nested = $this->writeTestFile('cache/responses/page.html', '<p>cached</p>');
        $snapshot = $this->take();

        file_put_contents($checkpoint, 'changed');
        unlink($audit);
        unlink($nested);
        $this->writeTestFile('checkpoints/checkpoint-2.json', 'added');
        $this->writeTestFile('cache/new-folder/deep/file.json', 'added');

        $snapshot->restore();

        $this->assertSame('{"heads":[1]}', file_get_contents($checkpoint));
        $this->assertSame("line one\n", file_get_contents($audit));
        $this->assertSame('{"verified_percentage":100}', file_get_contents($result));
        $this->assertSame('<p>cached</p>', file_get_contents($nested));
        $this->assertFileDoesNotExist(Config::testPath('checkpoints/checkpoint-2.json'));
        $this->assertDirectoryDoesNotExist(Config::testPath('cache/new-folder'));
        $this->assertSame(TestSnapshot::fingerprint(), $snapshot->savedFingerprint());
    }

    // A covered folder that did not exist at take() does not exist after the restore
    public function test_restore_removes_a_covered_folder_that_did_not_exist_at_take(): void
    {
        $this->removeFolder(Config::testPath('logs'));
        $snapshot = $this->take();

        $this->writeTestFile('logs/system-audit.log', 'written later');
        $snapshot->restore();

        $this->assertDirectoryDoesNotExist(Config::testPath('logs'));
    }

    // Documents completed before the snapshot still verify after damage and a restore
    public function test_restored_documents_still_verify(): void
    {
        foreach (['First', 'Second'] as $title) {
            $document = Fixtures::submit(['title' => $title]);
            Fixtures::advanceTo($document['id'], 'completed');
        }
        $snapshot = $this->take();

        Database::getInstance()->query("UPDATE document_logs SET remarks = 'forged'");
        $snapshot->restore();
        $audit = IntegrityAudit::run($this->fx['users']['admin']);

        $this->assertSame(100.0, (float) $audit['verified_percentage']);
        $this->assertSame(0, (int) $audit['invalid_logs']);
        $this->assertSame(0, (int) $audit['invalid_signatures']);
        $this->assertSame(0, (int) $audit['invalid_entry_seals']);
        $this->assertSame(0, (int) $audit['invalid_chain_seals']);
    }

    // A dump cut off in the middle of a statement fails the load
    public function test_a_restore_that_does_not_match_is_refused(): void
    {
        $snapshot = $this->take();
        $dump = (string) file_get_contents($snapshot->dumpFile());
        file_put_contents($snapshot->dumpFile(), substr($dump, 0, intdiv(strlen($dump), 2)));

        $this->expectException(RuntimeException::class);
        $snapshot->restore();
    }

    // A dump cut between tables loads cleanly, and the fingerprint comparison names the table left changed
    public function test_a_partial_restore_names_the_differing_table(): void
    {
        $snapshot = $this->take();
        $dump = (string) file_get_contents($snapshot->dumpFile());
        $cut = strpos($dump, '-- Table structure for table `departments`');
        $this->assertNotFalse($cut);
        file_put_contents($snapshot->dumpFile(), substr($dump, 0, $cut));
        Database::getInstance()->query("UPDATE departments SET name = 'Changed' WHERE name = 'Cash Unit'");

        try {
            $snapshot->restore();
            $this->fail('A partial restore must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('departments', $e->getMessage());
        }
    }

    // A file the restore did not bring back is named by its path
    public function test_a_file_that_differs_after_the_restore_is_named(): void
    {
        $this->writeTestFile('checkpoints/checkpoint-1.json', 'original');
        $snapshot = $this->take();
        $this->writeTestFile('checkpoints/checkpoint-1.json', 'changed');
        // Make the saved copy differ from the fingerprint, as a copy that failed would
        file_put_contents($snapshot->filesCopyPath('checkpoints/checkpoint-1.json'), 'damaged');

        try {
            $snapshot->restore();
            $this->fail('A restore with a wrong file must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('.test/checkpoints/checkpoint-1.json', $e->getMessage());
        }
    }

    // An open transaction on this connection would make the load wait on a metadata lock
    public function test_restore_is_refused_inside_a_transaction(): void
    {
        $snapshot = $this->take();
        $connection = Database::getInstance()->getConnection();
        $connection->beginTransaction();

        try {
            $snapshot->restore();
            $this->fail('A restore inside a transaction must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('transaction', $e->getMessage());
        } finally {
            $connection->rollBack();
        }
    }

    // The guard throws before any dump or load tool starts; the step stands in for the tool
    public function test_snapshot_refuses_a_database_that_is_not_a_test_database(): void
    {
        $started = false;
        $step = function () use (&$started): void {
            $started = true;
        };

        foreach ([['testing', 'dts'], ['production', 'dts_test'], ['testing', 'dts_test_backup']] as [$env, $database]) {
            try {
                TestSnapshot::runGuarded($env, $database, $step);
                $this->fail("{$env}/{$database} must be refused.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Refusing', $e->getMessage());
            }
        }
        $this->assertFalse($started);

        TestSnapshot::runGuarded('testing', 'dts_test', $step);
        $this->assertTrue($started);
    }

    // Remove a folder and everything in it
    private function removeFolder(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($path);
    }
}
