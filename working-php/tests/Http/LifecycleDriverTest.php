<?php

namespace Tests\Http;

use App\Common\Database\Database;
use Tests\Support\HttpClient;
use Tests\Support\LifecycleDriver;
use Tests\Support\SystemTestData;
use Tests\TestCase;

/**
 * The system test's lifecycle driver on the baseline accounts: a document from submission to release, the refusals of
 * a wrong department, and failures that name the document, the step and the action.
 */
class LifecycleDriverTest extends TestCase
{
    private int $counter = 0;

    // The driver for a server without rate limiting and the baseline staff accounts; the seams let a test change one run
    private function driver(?int $freezeBeforeStep = null, ?string $wrongPin = null, bool $changeRowDuringAttempt = false): LifecycleDriver
    {
        $server = HttpClient::startWithoutRateLimit();
        $staff = SystemTestData::staffByDepartment();

        return new class($server, $staff, $freezeBeforeStep, $wrongPin, $changeRowDuringAttempt) extends LifecycleDriver {
            public function __construct(HttpClient $server, array $staff, private ?int $frozenStep, private ?string $pin, private bool $changeRow)
            {
                parent::__construct($server, $staff);
            }

            // Freezes the document between the wrong-department attempt and the receipt at the given step
            protected function beforeReceive(int $documentId, int $step): void
            {
                if ($step === $this->frozenStep) {
                    Database::getInstance()->query("UPDATE documents SET status = 'frozen' WHERE id = :id", [':id' => $documentId]);
                }
            }

            protected function wrongDepartmentPin(): string
            {
                return $this->pin ?? parent::wrongDepartmentPin();
            }

            // Bumps the row's version during the attempt
            protected function afterWrongDepartmentAttempt(int $documentId, int $step): void
            {
                if ($this->changeRow) {
                    Database::getInstance()->query('UPDATE documents SET version = version + 1 WHERE id = :id', [':id' => $documentId]);
                }
            }
        };
    }

    // An installed document as SystemTestData::install() describes it, with an official purpose from the baseline
    private function document(array $route): array
    {
        $this->counter++;

        return [
            'title' => "SYS-driver-{$this->counter}",
            'guest_name' => "Driver Guest {$this->counter}",
            'guest_email' => "driver.guest.{$this->counter}@example.com",
            'guest_phone' => sprintf('09%09d', $this->counter),
            'district' => 'N/A',
            'department' => 'Records Unit',
            'purpose_id' => reset($this->fx['purposes']),
            'route' => $route,
        ];
    }

    // Number of log entries of a document
    private function entries(int $id): int
    {
        return (int) Database::getInstance()->query('SELECT COUNT(*) FROM document_logs WHERE document_id = :id', [':id' => $id])->fetchColumn();
    }

    // A document with a two-step route is submitted, finalized, received and completed twice, received back and released
    public function test_document_goes_from_submission_to_release(): void
    {
        $result = $this->driver()->run($this->document(['Cash Unit', 'Personnel Unit']));

        $row = Database::getInstance()->query('SELECT status, tracking_code FROM documents WHERE id = :id', [':id' => $result['id']])->fetch();
        $this->assertSame('completed', $row['status']);
        $this->assertSame($row['tracking_code'], $result['tracking_code']);
        $this->assertSame(8, $this->entries($result['id']));
        $this->assertSame(2, $result['steps']);
        $this->assertSame(2, $result['refusals']);
        $this->assertSame(7, $result['signed_actions']);
    }

    // The same department twice in a route is two steps, each received and completed
    public function test_a_department_that_appears_twice_gets_two_steps(): void
    {
        $result = $this->driver()->run($this->document(['Cash Unit', 'Personnel Unit', 'Cash Unit']));

        $this->assertSame(3, $result['steps']);
        $this->assertSame(10, $this->entries($result['id']));
        $this->assertSame(9, $result['signed_actions']);
    }

    // A Records Unit step between other departments is received and completed by the Records Officer
    public function test_a_records_unit_step_in_the_middle_is_handled_by_the_records_officer(): void
    {
        $result = $this->driver()->run($this->document(['Cash Unit', 'Records Unit', 'Personnel Unit']));

        $status = Database::getInstance()->query('SELECT status FROM documents WHERE id = :id', [':id' => $result['id']])->fetchColumn();
        $this->assertSame('completed', $status);
        $this->assertSame(10, $this->entries($result['id']));
        $recordsOfficerEntries = Database::getInstance()->query(
            "SELECT COUNT(*) FROM document_logs dl JOIN users u ON u.id = dl.user_id WHERE dl.document_id = :id AND u.email = 'records.unit' AND dl.action IN ('Received', 'Processing Complete')",
            [':id' => $result['id']]
        )->fetchColumn();
        $this->assertGreaterThanOrEqual(2, (int) $recordsOfficerEntries);
    }

    // A department that is not at the step is refused and leaves the row and the entries as they were
    public function test_wrong_department_changes_nothing(): void
    {
        $driver = $this->driver();
        $result = $driver->run($this->document(['Cash Unit']));

        // The driver itself compares row and entries around each refused attempt; it recorded one refusal and no extra entry
        $this->assertSame(1, $result['refusals']);
        $this->assertSame(6, $this->entries($result['id']));

        // The department that tried (the first other one in name order) signed nothing
        $attempts = Database::getInstance()->query(
            "SELECT COUNT(*) FROM document_logs dl JOIN users u ON u.id = dl.user_id WHERE dl.document_id = :id AND u.email = 'personnel.unit'",
            [':id' => $result['id']]
        )->fetchColumn();
        $this->assertSame(0, (int) $attempts);
    }

    // A document that cannot be received at its step stops the run with its title, the step and the action
    public function test_a_refused_action_stops_with_document_step_and_action(): void
    {
        $document = $this->document(['Cash Unit', 'Personnel Unit']);

        try {
            $this->driver(2)->run($document);
            $this->fail('The run should have stopped at step 2.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($document['title'], $e->getMessage());
            $this->assertStringContainsString('step 2', $e->getMessage());
            $this->assertStringContainsString('action receive', $e->getMessage());
            $this->assertStringNotContainsString('Personnel Unit', $e->getMessage());
        }
    }

    // An attempt refused for another reason than the department (no PIN, so the scan stops before the workflow) is not accepted as a refusal
    public function test_a_refusal_for_another_reason_is_not_a_wrong_department_refusal(): void
    {
        $document = $this->document(['Cash Unit']);

        try {
            $this->driver(null, '')->run($document);
            $this->fail('The run should have stopped at the wrong-department attempt.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($document['title'], $e->getMessage());
            $this->assertStringContainsString('step 1', $e->getMessage());
            $this->assertStringContainsString('action wrong department', $e->getMessage());
            $this->assertStringNotContainsString('Cash Unit', $e->getMessage());
        }
    }

    // A document row that changes during the wrong-department attempt stops the run
    public function test_a_row_that_changes_during_the_attempt_stops_the_run(): void
    {
        $document = $this->document(['Cash Unit']);

        try {
            $this->driver(null, null, true)->run($document);
            $this->fail('The run should have stopped at the wrong-department attempt.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($document['title'], $e->getMessage());
            $this->assertStringContainsString('step 1', $e->getMessage());
            $this->assertStringContainsString('action wrong department', $e->getMessage());
            $this->assertStringNotContainsString('Cash Unit', $e->getMessage());
        }
    }
}
