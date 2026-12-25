<?php

namespace App\Common\Middleware;

use App\Common\Database\Database;
use App\Modules\Integrity\AccountSealService;

/**
 * Authentication and Key Setup Guard Middleware.
 *
 * Enforces session authentication, ends the sessions of deactivated accounts, keeps the session's copy of the
 * account (name, role, department) current, and verifies that users have
 * initialized their Ed25519 digital signature key pair before allowing state-mutating requests.
 */
class AuthMiddleware
{
    /**
     * Inspects the active user session, account state and key initialization status.
     */
    public function handle()
    {
        // Require active session — unauthenticated requests are refused immediately to prevent unauthorized route execution
        if (!isset($_SESSION['user_id'])) {
            $this->refuse();
        }

        $uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/';
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        // End a session that has been idle for longer than the limit. Background requests (the notification poll,
        // chart data) check the limit but do not count as activity, so an open, unattended tab still expires.
        $now = time();
        $lastActivity = (int) ($_SESSION['last_activity'] ?? $now);
        if ($now - $lastActivity > \App\Common\Http\SessionService::lifetime()) {
            $this->endSession("Your session has expired. Please sign in again.");
        }
        if (!str_starts_with($uri, '/api/') || !isset($_SESSION['last_activity'])) {
            $_SESSION['last_activity'] = $now;
        }

        // Re-read the account on every request (before the session lock is released) so a deactivation applies immediately
        $db = Database::getInstance();
        $user = $db->query(
            "SELECT u.*, d.name AS department_name
             FROM users u LEFT JOIN departments d ON d.id = u.department_id
             WHERE u.id = :id AND u.deactivated_at IS NULL",
            ['id' => $_SESSION['user_id']]
        )->fetch();
        if (!$user) {
            $this->endSession("Your account is no longer active.");
        }

        // A role, password or key written straight into the database fails the account's seal
        if (!AccountSealService::accountIsTrusted($user)) {
            error_log("Refused user {$user['id']}: the account does not match its seal (php scripts/seal-accounts.php lists such accounts).");
            $this->endSession(AccountSealService::REFUSAL);
        }

        // A sign-in password reset or change raises the account's session version; a session started before
        // that (or, for a session without a stored version, any raise above 0) ends here
        if ((int) ($_SESSION['session_version'] ?? 0) !== (int) $user['session_version']) {
            $this->endSession("Your password was reset. Please sign in again.");
        }

        // Keep the session's copy of the account (name, role, department) equal to the database, so an admin's edit
        // (a demotion, a move to another department) applies on the user's next request instead of at their next login
        $_SESSION['user_name'] = $user['name'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['department_id'] = $user['department_id'];

        // The department name is only present for accounts that have a department, as at login
        if ($user['department_name'] !== null) {
            $_SESSION['department_name'] = $user['department_name'];
        } else {
            unset($_SESSION['department_name']);
        }

        // Release the session write lock early ONLY for read-only API requests (e.g. chart/polling GET endpoints).
        // For state-mutating requests and web page renders, keep session write open so controllers can set
        // $_SESSION['success'], $_SESSION['error'], and $_SESSION['info'] flash messages.
        if ($method === 'GET' && str_starts_with($uri, '/api/')) {
            session_write_close();
        }

        // Enforce mandatory security key setup for all routes except the key setup page and logout endpoint
        if ($uri !== '/security-key' && $uri !== '/logout') {
            // Check if user has initialized their cryptographic signing keys
            $needsKey = is_null($user['security_key_set_at']);
            $_SESSION['needs_security_key'] = $needsKey;

            // Block POST operations if security key setup is missing to ensure no unsigned document transactions occur
            if ($needsKey && $method === 'POST') {
                $_SESSION['error'] = "You must set up your security key first.";
                header("Location: /");
                exit;
            }
        }
    }

    /**
     * Drop the authenticated session but keep a fresh, anonymous one for the flash message and CSRF token.
     */
    private function endSession(string $message): never
    {
        \App\Common\Http\SessionService::endAuthenticatedSession($message);

        $this->refuse($message);
    }

    /**
     * Answer an unauthenticated request: 401 JSON for scripts (so a poller never follows a redirect to the
     * login page and consumes its flash message), a redirect to the login page for page requests.
     */
    private function refuse(string $message = 'Your session has ended. Please sign in again.'): never
    {
        // Background pollers and fetch calls parse JSON, so they must not receive an HTML page
        if (request_expects_json()) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $message]);
            exit;
        }

        // (For in-app navigation PjaxRedirect turns this redirect into a header, so the message is kept for /login)
        header("Location: /login");
        exit;
    }
}
