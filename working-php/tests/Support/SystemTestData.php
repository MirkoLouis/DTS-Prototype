<?php

namespace Tests\Support;

use App\Common\Database\Database;

/**
 * Draws documents from the route candidates with a seed and sets up what they need in the test database.
 * Only section names and the purpose category come from the export; titles and guests are generated.
 */
final class SystemTestData
{
    private const RECORDS_UNIT = 'Records Unit';
    private const USERNAME_PREFIX = 'system.unit.';

    // The kiosk form's district choices (src/Views/guest/welcome.php)
    private const DISTRICTS = [
        'East I District', 'East II District', 'South I District', 'South II District', 'West I District',
        'West II District', 'North I District', 'North II District', 'North III District', 'City Central District', 'N/A',
    ];

    /**
     * Draw $count candidates with the seed, returned in time order. Does not depend on the input order.
     *
     * @param list<array{purpose:string, route:list<string>, when:string, action:int, from:string}> $candidates
     * @return list<array{purpose:string, route:list<string>, when:string, action:int, from:string}>
     * @throws \RuntimeException when there are fewer candidates than $count
     */
    public static function draw(array $candidates, int $count, int $seed): array
    {
        if ($count < 1) {
            throw new \RuntimeException("Cannot draw $count documents.");
        }
        if (count($candidates) < $count) {
            throw new \RuntimeException(sprintf('The export has %d usable documents, fewer than the %d asked for.', count($candidates), $count));
        }

        // Fix the order first so the seed picks the same documents whatever order the rows came in
        $ordered = array_values($candidates);
        usort($ordered, fn(array $a, array $b) => [$a['when'], $a['action']] <=> [$b['when'], $b['action']]);

        $randomizer = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $keys = $randomizer->pickArrayKeys($ordered, $count);
        sort($keys);

        return array_map(fn(int $key) => $ordered[$key], $keys);
    }

    /**
     * Create the departments, staff accounts and purposes the drawn documents need and describe each document.
     *
     * @param list<array{purpose:string, route:list<string>, when:string, action:int, from:string}> $drawn
     * @return list<array{title:string, guest_name:string, guest_email:string, guest_phone:string, district:string, department:string, purpose_id:int, purpose:string, route:list<string>}>
     */
    public static function install(array $drawn, string $runLabel): array
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $runLabel) !== 1) {
            throw new \InvalidArgumentException('The run label may contain only letters, digits, underscore and hyphen.');
        }

        $db = TestDatabase::guardedDb();
        $departments = [];
        $purposes = [];
        $documents = [];
        foreach (array_values($drawn) as $index => $candidate) {
            $number = $index + 1;
            $resolve = function (string $name) use ($db, &$departments): string {
                return $departments[$name] ??= self::storedDepartment($db, $name);
            };

            $submitting = trim($candidate['from']) === '' ? self::RECORDS_UNIT : $candidate['from'];
            $route = self::collapseNeighbours(array_map($resolve, $candidate['route']));
            $department = $resolve($submitting);
            $purposes[$candidate['purpose']] ??= self::officialPurpose($db, $candidate['purpose']);

            $documents[] = [
                'title' => "SYS-$runLabel-$number",
                'guest_name' => "System Guest $number",
                'guest_email' => "system.guest.$number@example.com",
                'guest_phone' => sprintf('09%09d', $number),
                'district' => self::DISTRICTS[$index % count(self::DISTRICTS)],
                'department' => $department,
                'purpose_id' => $purposes[$candidate['purpose']],
                'purpose' => $candidate['purpose'],
                'route' => $route,
            ];
        }

        // Accounts last, so every department of the whole draw is known and each gets one
        $names = [];
        foreach ($documents as $document) {
            array_push($names, $document['department'], ...$document['route']);
        }
        self::addMissingStaff($db, array_values(array_unique($names)));

        return $documents;
    }

    /**
     * The username of one staff account per department that has a user (the first by id).
     *
     * @return array<string,string> department name => username
     */
    public static function staffByDepartment(): array
    {
        $rows = TestDatabase::guardedDb()->query('SELECT d.name AS department, u.email AS username FROM users u JOIN departments d ON d.id = u.department_id ORDER BY u.id')->fetchAll();
        $staff = [];
        foreach ($rows as $row) {
            $staff[$row['department']] ??= $row['username'];
        }

        return $staff;
    }

    /**
     * The stored name of a department; the database's collation decides which names are equal. Creates it when missing.
     */
    private static function storedDepartment(Database $db, string $name): string
    {
        $row = $db->query('SELECT name FROM departments WHERE name = :n', [':n' => $name])->fetch();
        if ($row) {
            return $row['name'];
        }
        $db->query('INSERT INTO departments (name, created_at, updated_at) VALUES (:n, NOW(), NOW())', [':n' => $name]);

        return $name;
    }

    /**
     * Merge two neighbouring steps that are the same department; a later return stays a step.
     *
     * @param list<string> $route
     * @return list<string>
     */
    private static function collapseNeighbours(array $route): array
    {
        $collapsed = [];
        foreach ($route as $name) {
            if ($collapsed !== [] && end($collapsed) === $name) {
                continue;
            }
            $collapsed[] = $name;
        }

        return $collapsed;
    }

    /**
     * The id of the official purpose named by a category, with an empty suggested route; created once.
     */
    private static function officialPurpose(Database $db, string $category): int
    {
        $row = $db->query('SELECT id FROM purposes WHERE name = :n AND is_official = 1', [':n' => $category])->fetch();
        if ($row) {
            return (int) $row['id'];
        }
        $db->query("INSERT INTO purposes (name, is_official, requirements, suggested_route, created_at, updated_at) VALUES (:n, 1, '[]', '[]', NOW(), NOW())", [':n' => $category]);

        return (int) $db->getConnection()->lastInsertId();
    }

    /**
     * Give every named department without a user one staff account.
     *
     * @param list<string> $names stored department names
     */
    private static function addMissingStaff(Database $db, array $names): void
    {
        $staffed = self::staffByDepartment();
        $next = self::nextUsernameNumber($db);
        foreach ($names as $name) {
            if (isset($staffed[$name])) {
                continue;
            }
            $departmentId = (int) $db->query('SELECT id FROM departments WHERE name = :n', [':n' => $name])->fetch()['id'];
            TestDatabase::addStaff(self::USERNAME_PREFIX . $next, "System Staff $next", $departmentId);
            $next++;
        }
    }

    /**
     * The number after the highest existing system.unit.<n> username.
     */
    private static function nextUsernameNumber(Database $db): int
    {
        $usernames = $db->query('SELECT email FROM users WHERE email LIKE :p', [':p' => self::USERNAME_PREFIX . '%'])->fetchAll(\PDO::FETCH_COLUMN);
        $numbers = array_map(fn(string $username) => (int) substr($username, strlen(self::USERNAME_PREFIX)), $usernames);

        return ($numbers === [] ? 0 : max($numbers)) + 1;
    }
}
