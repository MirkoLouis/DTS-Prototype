<?php

namespace Tests\Support;

use App\Common\Database\Database;
use RuntimeException;

/**
 * Drives one document from the guest kiosk form to release over the HTTP routes, with one signed-in session per
 * account for the whole run. After every request it checks the redirect and the document row, because a refused
 * action can redirect to the same page as a successful one.
 */
class LifecycleDriver
{
    private const RECORDS_UNIT = 'Records Unit';
    private const RECORDS_OFFICER = 'records.unit';

    // Start of the console message that DocumentPolicy's refusal leaves for the browser (DocumentController::scan())
    private const DENIED_PREFIX = 'Action Denied';

    // Sessions by username, created on first use
    private array $sessions = [];
    private Database $db;

    /**
     * @param HttpClient $server the server under test; every session is a new client for its address
     * @param array<string,string> $staffByDepartment department name => username of its staff account
     */
    public function __construct(private HttpClient $server, private array $staffByDepartment)
    {
        $this->db = TestDatabase::guardedDb();
    }

    /**
     * Run one installed document through submission, every route step, the receipt back and release.
     *
     * @param array{title:string, guest_name:string, guest_email:string, guest_phone:string, district:string, department:string, purpose_id:int, route:list<string>} $document
     * @return array{id: int, tracking_code: string, steps: int, refusals: int, signed_actions: int}
     * @throws RuntimeException naming the document's title, the step number and the action
     */
    public function run(array $document): array
    {
        $title = $document['title'];
        $steps = count($document['route']);
        $signed = 0;
        $refusals = 0;

        [$id, $trackingCode] = $this->submit($document);
        $entries = $this->expectState($title, 0, 'submit', $id, 'pending', 0, 1);

        $this->finalize($title, $id, $document['route']);
        $signed++;
        $entries = $this->expectState($title, 0, 'finalize', $id, 'in_transit', 1, $entries + 1);

        foreach ($document['route'] as $index => $department) {
            $step = $index + 1;
            $this->refuseWrongDepartment($title, $step, $id, $trackingCode, $department);
            $refusals++;
            $this->beforeReceive($id, $step);

            $user = $this->staffFor($title, $step, 'receive', $department);
            $this->scan($title, $step, 'receive', $user, $trackingCode, '/tasks', '/tasks');
            $entries = $this->expectState($title, $step, 'receive', $id, 'processing', $step, $entries + 1);

            $this->complete($title, $step, $user, $id);
            $entries = $this->expectState($title, $step, 'complete', $id, 'in_transit', $step + 1, $entries + 1);
            $signed += 2;
        }

        $finalStep = $steps + 1;
        $this->scan($title, $finalStep, 'receive back', self::RECORDS_OFFICER, $trackingCode, '/releasing', '/releasing');
        $entries = $this->expectState($title, $finalStep, 'receive back', $id, 'ready_for_release', $finalStep, $entries + 1);

        $this->release($title, $finalStep, $id);
        $this->expectState($title, $finalStep, 'release', $id, 'completed', $finalStep, $entries + 1);

        return ['id' => $id, 'tracking_code' => $trackingCode, 'steps' => $steps, 'refusals' => $refusals, 'signed_actions' => $signed + 2];
    }

    /**
     * Called after the wrong-department attempt and before the correct department receives the document at a step.
     * Does nothing; a test overrides it to change the document between the two.
     */
    protected function beforeReceive(int $documentId, int $step): void
    {
    }

    /**
     * The Security PIN the wrong-department attempt is posted with; a test overrides it to make the refusal come from the PIN.
     */
    protected function wrongDepartmentPin(): string
    {
        return TestDatabase::PIN;
    }

    /**
     * Called after the wrong-department attempt and before its row and entry check; a test overrides it to change the
     * document during the attempt.
     */
    protected function afterWrongDepartmentAttempt(int $documentId, int $step): void
    {
    }

    /**
     * Submit the kiosk form as a new guest and return the document id and tracking code from the redirect.
     *
     * @return array{0:int, 1:string}
     */
    private function submit(array $document): array
    {
        $guest = new HttpClient($this->server->baseUrl());
        $guest->get('/');
        $fields = array_intersect_key($document, array_flip(['guest_name', 'guest_email', 'guest_phone', 'district', 'department', 'title', 'purpose_id']));
        $response = $guest->post('/submit-document', $fields, true, '/');

        $location = $response['headers']['location'] ?? '';
        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $isSuccess = $response['status'] === 302 && parse_url($location, PHP_URL_PATH) === '/success';
        if (!$isSuccess || !isset($query['tracking_code'], $query['document_id'])) {
            throw $this->failure($document['title'], 0, 'submit', "expected a redirect to /success, got HTTP {$response['status']} to {$location}");
        }

        return [(int) $query['document_id'], (string) $query['tracking_code']];
    }

    /**
     * Finalize the intake as the Records Officer with the exported route.
     *
     * @param list<string> $route
     */
    private function finalize(string $title, int $id, array $route): void
    {
        $this->post($title, 0, 'finalize', self::RECORDS_OFFICER, "/documents/{$id}/manage", "/documents/{$id}/finalize", [
            'final_route' => json_encode($route, JSON_THROW_ON_ERROR),
            'pin' => TestDatabase::PIN,
        ], '/intake');
    }

    /**
     * A department that is not at this step tries to receive the document; nothing may change.
     */
    private function refuseWrongDepartment(string $title, int $step, int $id, string $trackingCode, string $currentDepartment): void
    {
        $user = $this->wrongUser($title, $step, $currentDepartment);
        $rowBefore = $this->row($id);
        $entriesBefore = $this->entryCount($id);

        $this->scan($title, $step, 'wrong department', $user, $trackingCode, '/tasks', '/tasks', $this->wrongDepartmentPin());
        $this->afterWrongDepartmentAttempt($id, $step);

        if ($this->row($id) !== $rowBefore || $this->entryCount($id) !== $entriesBefore) {
            throw $this->failure($title, $step, 'wrong department', 'the document row or its entries changed after a refused attempt');
        }
        $this->assertRefusedForWrongDepartment($title, $step, $user);
    }

    /**
     * Load the page the refusal redirects to and check that it carries the denial of a department that is not at the
     * step. An unchanged row alone would also pass a rejected CSRF token or PIN. The page text is never put in a message,
     * because the workflow's own messages can name a department.
     */
    private function assertRefusedForWrongDepartment(string $title, int $step, string $user): void
    {
        $page = $this->session($user)->get('/tasks')['body'];
        $found = preg_match('/<script type="application\/json" id="dts-console-error">(.*?)<\/script>/s', $page, $match) === 1;
        $message = $found ? json_decode($match[1], true) : null;
        if (!is_string($message) || !str_starts_with($message, self::DENIED_PREFIX)) {
            throw $this->failure($title, $step, 'wrong department', 'the page after the attempt does not show the denial of a wrong department');
        }
    }

    /**
     * The staff account of the first department in name order that is not the current one.
     */
    private function wrongUser(string $title, int $step, string $currentDepartment): string
    {
        $names = array_keys($this->staffByDepartment);
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if ($name !== $currentDepartment) {
                return $this->staffByDepartment[$name];
            }
        }

        throw $this->failure($title, $step, 'wrong department', 'no other department has a staff account');
    }

    /**
     * The staff account for a step's department.
     */
    private function staffFor(string $title, int $step, string $action, string $department): string
    {
        return $this->staffByDepartment[$department] ?? throw $this->failure($title, $step, $action, 'the step\'s department has no staff account');
    }

    /**
     * Scan a tracking code as a user from the page that shows the scan form.
     */
    private function scan(string $title, int $step, string $action, string $user, string $trackingCode, string $page, string $expectedRedirect, string $pin = TestDatabase::PIN): void
    {
        $this->post($title, $step, $action, $user, $page, '/documents/scan', ['tracking_code' => $trackingCode, 'pin' => $pin], $expectedRedirect);
    }

    /**
     * Complete the step the user's department is processing.
     */
    private function complete(string $title, int $step, string $user, int $id): void
    {
        $this->post($title, $step, 'complete', $user, '/tasks', "/tasks/{$id}/complete", ['pin' => TestDatabase::PIN], '/tasks');
    }

    /**
     * Release the document as the Records Officer.
     */
    private function release(string $title, int $step, int $id): void
    {
        $this->post($title, $step, 'release', self::RECORDS_OFFICER, '/releasing', "/releasing/{$id}/complete", ['pin' => TestDatabase::PIN], '/releasing');
    }

    /**
     * GET the page a form is posted from, POST the form with that page as referer, and check the redirect target.
     */
    private function post(string $title, int $step, string $action, string $user, string $page, string $path, array $fields, string $expectedRedirect): void
    {
        $session = $this->session($user);
        $session->get($page);
        $response = $session->post($path, $fields, true, $page);

        $location = (string) ($response['headers']['location'] ?? '');
        if ($response['status'] !== 302 || $location !== $expectedRedirect) {
            throw $this->failure($title, $step, $action, "expected a redirect to {$expectedRedirect}, got HTTP {$response['status']} to {$location}");
        }
    }

    /**
     * The signed-in session of an account; signs in once.
     */
    private function session(string $username): HttpClient
    {
        if (!isset($this->sessions[$username])) {
            $session = new HttpClient($this->server->baseUrl());
            $session->loginAs($username);
            $this->sessions[$username] = $session;
        }

        return $this->sessions[$username];
    }

    /**
     * Check the document row and entry count after an action; returns the entry count.
     */
    private function expectState(string $title, int $step, string $action, int $id, string $status, int $currentStep, int $entries): int
    {
        $row = $this->row($id);
        if ($row['status'] !== $status || (int) $row['current_step'] !== $currentStep) {
            throw $this->failure($title, $step, $action, "expected status {$status} at step {$currentStep}, found {$row['status']} at step {$row['current_step']}");
        }
        $count = $this->entryCount($id);
        if ($count !== $entries) {
            throw $this->failure($title, $step, $action, "expected {$entries} log entries, found {$count}");
        }

        return $count;
    }

    /**
     * The document row.
     */
    private function row(int $id): array
    {
        return $this->db->query('SELECT * FROM documents WHERE id = :id', [':id' => $id])->fetch() ?: [];
    }

    /**
     * The number of log entries of a document.
     */
    private function entryCount(int $id): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM document_logs WHERE document_id = :id', [':id' => $id])->fetchColumn();
    }

    /**
     * The failure that names the document's title, the step and the action; the reason holds no department name.
     */
    private function failure(string $title, int $step, string $action, string $reason): RuntimeException
    {
        return new RuntimeException("Document {$title}, step {$step}, action {$action}: {$reason}");
    }
}
