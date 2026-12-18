<?php

namespace Tests\Workflow;

use App\Common\Database\Database;
use App\Modules\Integrity\DigitalSignatureService;
use App\Modules\Integrity\HashChainService;
use App\Research\RouteReplay;
use Tests\Support\SystemTestData;
use Tests\Support\TestDatabase;
use Tests\TestCase;

/**
 * The system test's draw and setup, on the synthetic legacy-routes-system.csv (12 usable documents).
 */
class SystemTestDataTest extends TestCase
{
    // The fixture's candidates in time order
    private function candidates(): array
    {
        return (new RouteReplay())->candidates(fn() => RouteReplay::readCsv(BASE_PATH . '/tests/Fixtures/legacy-routes-system.csv'));
    }

    // A candidate with the given route and submitting section
    private function candidate(array $route, string $from = 'Records Unit', string $purpose = 'for action'): array
    {
        return ['purpose' => $purpose, 'route' => $route, 'when' => '2022-03-01 08:00:00', 'action' => 1, 'from' => $from];
    }

    // Ids of the drawn documents, to compare draws
    private function actions(array $drawn): array
    {
        return array_column($drawn, 'action');
    }

    // Rows of one table that match a name under the database collation
    private function countNamed(string $table, string $name): int
    {
        return (int) Database::getInstance()->query("SELECT COUNT(*) AS c FROM `$table` WHERE name = :n", [':n' => $name])->fetch()['c'];
    }

    // The same seed draws the same documents
    public function test_same_seed_gives_the_same_documents(): void
    {
        $candidates = $this->candidates();
        $this->assertSame(
            $this->actions(SystemTestData::draw($candidates, 5, 1)),
            $this->actions(SystemTestData::draw($candidates, 5, 1))
        );
    }

    // Seeds 1 and 2 draw different sets of 5 of the 12
    public function test_another_seed_gives_another_draw(): void
    {
        $candidates = $this->candidates();
        $this->assertNotSame(
            $this->actions(SystemTestData::draw($candidates, 5, 1)),
            $this->actions(SystemTestData::draw($candidates, 5, 2))
        );
    }

    // The draw is sorted by time and does not depend on the order of the input
    public function test_draw_does_not_depend_on_row_order(): void
    {
        $candidates = $this->candidates();
        $drawn = SystemTestData::draw($candidates, 5, 1);
        $this->assertSame($this->actions($drawn), $this->actions(SystemTestData::draw(array_reverse($candidates), 5, 1)));
        $this->assertSame(array_values(array_unique(array_column($drawn, 'when'))), array_column($drawn, 'when'));
        $sorted = array_column($drawn, 'when');
        sort($sorted);
        $this->assertSame($sorted, array_column($drawn, 'when'));
    }

    // Asking for more than exist is refused with both numbers
    public function test_too_few_usable_documents_is_refused_with_both_numbers(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/13.*12|12.*13/');
        SystemTestData::draw($this->candidates(), 13, 1);
    }

    // Every route and submitting department exists and has exactly one user
    public function test_every_route_and_submitting_department_exists_with_one_staff_account(): void
    {
        $drawn = SystemTestData::draw($this->candidates(), 12, 1);
        $documents = SystemTestData::install($drawn, 'run1');

        $needed = [];
        foreach ($documents as $document) {
            $needed = array_merge($needed, $document['route'], [$document['department']]);
        }
        $needed = array_unique($needed);
        $this->assertContains('Budget Services', $needed);

        foreach ($needed as $name) {
            $this->assertSame(1, $this->countNamed('departments', $name), "department $name");
            $users = Database::getInstance()->query('SELECT COUNT(*) AS c FROM users u JOIN departments d ON d.id = u.department_id WHERE d.name = :n', [':n' => $name])->fetch();
            $this->assertSame(1, (int) $users['c'], "staff of $name");
        }
        $staff = SystemTestData::staffByDepartment();
        foreach ($needed as $name) {
            $this->assertArrayHasKey($name, $staff);
        }
        $this->assertSame('records.unit', $staff['Records Unit']);
        $this->assertSame('cash.unit', $staff['Cash Unit']);
        $this->assertMatchesRegularExpression('/^system\.unit\.\d+$/', $staff['Budget Services']);
    }

    // Names MySQL treats as equal become one department; routes carry the stored name
    public function test_names_equal_under_the_database_collation_become_one_department(): void
    {
        $same = Database::getInstance()->query("SELECT 'Budget Sérvices' = 'Budget Services' AS e")->fetch()['e'];
        $this->assertSame(1, (int) $same, 'Harness error: the database collation is accent-sensitive.');

        $drawn = [
            $this->candidate(['Cash Unit', 'CASH UNIT', 'Budget Sérvices']),
            $this->candidate(['Budget Services', 'Budget Sérvices'], 'CASH UNIT'),
        ];
        $documents = SystemTestData::install($drawn, 'run1');

        $this->assertSame(1, $this->countNamed('departments', 'Cash Unit'));
        $this->assertSame(1, $this->countNamed('departments', 'Budget Services'));
        $stored = Database::getInstance()->query("SELECT name FROM departments WHERE name = 'Budget Services'")->fetch()['name'];

        // Two neighbours that are the same department collapse into one step
        $this->assertSame(['Cash Unit', $stored], $documents[0]['route']);
        $this->assertSame([$stored], $documents[1]['route']);
        $this->assertSame('Cash Unit', $documents[1]['department']);
        $this->assertSame(1, (int) Database::getInstance()->query("SELECT COUNT(*) AS c FROM users u JOIN departments d ON d.id = u.department_id WHERE d.name = 'Cash Unit'")->fetch()['c']);
    }

    // A department that returns later, not next to itself, stays a second step
    public function test_a_department_that_returns_later_stays_a_second_step(): void
    {
        $documents = SystemTestData::install([$this->candidate(['Cash Unit', 'Supply Unit', 'cash unit'])], 'run1');
        $this->assertSame(['Cash Unit', 'Supply Unit', 'Cash Unit'], $documents[0]['route']);
    }

    // An empty submitting section is the Records Unit, which keeps its account
    public function test_an_empty_submitting_section_becomes_the_records_unit(): void
    {
        $documents = SystemTestData::install([$this->candidate(['Cash Unit'], '')], 'run1');
        $this->assertSame('Records Unit', $documents[0]['department']);
        $this->assertSame('records.unit', SystemTestData::staffByDepartment()['Records Unit']);
    }

    // One official purpose per category, empty suggested route, shared by documents of the same category
    public function test_each_category_gets_one_official_purpose_without_a_suggested_route(): void
    {
        $documents = SystemTestData::install(SystemTestData::draw($this->candidates(), 12, 1), 'run1');
        $categories = array_unique(array_column($this->candidates(), 'purpose'));

        $this->assertCount(count($categories), array_unique(array_column($documents, 'purpose_id')));
        foreach ($categories as $category) {
            $rows = Database::getInstance()->query('SELECT is_official, suggested_route FROM purposes WHERE name = :n', [':n' => $category])->fetchAll();
            $this->assertCount(1, $rows, $category);
            $this->assertSame(1, (int) $rows[0]['is_official']);
            $this->assertSame([], json_decode($rows[0]['suggested_route'], true));
        }
        foreach ($documents as $document) {
            $this->assertContains($document['purpose'], $categories);
        }
    }

    // Titles are numbered from the run label; guest data passes the kiosk form's validation
    public function test_titles_and_guests_are_generated(): void
    {
        $documents = SystemTestData::install(SystemTestData::draw($this->candidates(), 3, 1), 'run1');
        $this->assertSame(['SYS-run1-1', 'SYS-run1-2', 'SYS-run1-3'], array_column($documents, 'title'));

        $districts = ['East I District', 'East II District', 'South I District', 'South II District', 'West I District', 'West II District', 'North I District', 'North II District', 'North III District', 'City Central District', 'N/A'];
        foreach ($documents as $document) {
            $this->assertNotSame('', trim($document['guest_name']));
            $this->assertNotFalse(filter_var($document['guest_email'], FILTER_VALIDATE_EMAIL));
            $this->assertNotSame('', trim($document['guest_phone']));
            $this->assertContains($document['district'], $districts);
        }
        $this->assertCount(3, array_unique(array_column($documents, 'guest_email')));
    }

    // A run label that cannot be part of a title is refused
    public function test_an_unsafe_run_label_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SystemTestData::install([$this->candidate(['Cash Unit'])], 'run 1');
    }

    // A staff account added by setup signs with the fixture PIN through the workflow's signature service
    public function test_added_staff_can_sign_with_the_fixture_pin(): void
    {
        SystemTestData::install([$this->candidate(['Supply Unit'])], 'run1');
        $userId = (int) Database::getInstance()->query('SELECT id FROM users WHERE email = :e', [':e' => SystemTestData::staffByDepartment()['Supply Unit']])->fetch()['id'];

        DigitalSignatureService::clearKeyCache();
        $createdAt = date('Y-m-d H:i:s');
        $message = HashChainService::signedMessage(1, 'Test', HashChainService::logTimestamp($createdAt), 'prev', 'state', 'remarks');
        $signature = DigitalSignatureService::signAction($userId, TestDatabase::PIN, $message);

        $this->assertTrue(DigitalSignatureService::verifySignature($userId, $createdAt, $message, $signature)['valid']);
        $this->assertFalse(DigitalSignatureService::verifySignature($userId, $createdAt, $message . 'x', $signature)['valid']);
    }
}
