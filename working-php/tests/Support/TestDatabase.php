<?php

namespace Tests\Support;

use App\Common\Database\Database;
use App\Common\Database\SqlScriptRunner;

/**
 * Rebuilds and seeds the test database. Always runs TestGuard first.
 */
class TestDatabase
{
    public const PIN = '123456';
    // Sign-in password of every fixture user: not the default 'password', so a test login raises no password reminder
    public const PASSWORD = 'Fixture-Pass-2026';

    // bcrypt (cost 10) of PASSWORD, computed once so seeding stays fast
    private const PASSWORD_HASH = '$2y$10$cQgY8zv5tAuC1uqp.iGdp.tEB87OjvZAxOi0V1q8aIV46DrDh14py';

    public const DEPARTMENTS = [
        'Records Unit', 'Cash Unit', 'Administrative Unit', 'Personnel Unit', 'Supply Unit',
        'Budget Unit', 'Accounting Unit', 'Legal Unit', 'Health and Nutrition',
        'Bids and Awards Committee Unit', 'Schools Division Superintendent Office',
        'Assistant Schools Division Superintendent Office', 'Curriculum Implementation Division',
        'School Governance and Operations Division', 'ICT Unit',
    ];

    // name => suggested route (copied from scripts/seeders/setup-production-db.js)
    public const PURPOSES = [
        'CAV Request (Certification, Authentication, and Verification)' => ['Records Unit', 'Schools Division Superintendent Office'],
        'Request for Certified True Copy (CTC)' => ['Records Unit'],
        'Correction of School Entries' => ['Records Unit', 'Legal Unit'],
        'Submission of Application Documents (Ranking)' => ['Personnel Unit', 'Records Unit'],
        'Request for Service Record' => ['Personnel Unit'],
        'Request for Certificate of Employment (COE)' => ['Personnel Unit'],
        'Request for Approval to Conduct Study/Survey' => ['Records Unit', 'Schools Division Superintendent Office'],
        'Request for Data/Statistics' => ['Records Unit'],
        'Application for Government Permit/Recognition' => ['Records Unit', 'Schools Division Superintendent Office'],
        'Filing of Administrative Complaint' => ['Legal Unit', 'Schools Division Superintendent Office'],
        'Proposal for Partnership (MOA/MOU)' => ['Schools Division Superintendent Office'],
        'Processing of First Salary' => ['Personnel Unit', 'Budget Unit', 'Accounting Unit', 'Cash Unit'],
        'Retirement Claims' => ['Personnel Unit', 'Accounting Unit', 'Schools Division Superintendent Office'],
        'Request for Use of Division Facilities/Vehicle' => ['Administrative Unit', 'Assistant Schools Division Superintendent Office'],
        'Request for Office Supplies/Equipment (RIS)' => ['Supply Unit', 'Administrative Unit'],
        'Submission of Bid Documents (Project Tender)' => ['Bids and Awards Committee Unit', 'Legal Unit'],
        'Submission of Nutritional Status Report (SF13)' => ['Health and Nutrition', 'Curriculum Implementation Division'],
        'Request for Learning Resources/Textbooks' => ['Curriculum Implementation Division'],
        'Submission of School Monitoring and Evaluation Report' => ['School Governance and Operations Division', 'Assistant Schools Division Superintendent Office'],
        'Request for Archived Document Retrieval' => ['Records Unit', 'Legal Unit', 'Schools Division Superintendent Office'],
        'Records Authentication and Verification (RAV)' => ['Records Unit', 'Personnel Unit', 'Administrative Unit'],
        'Disposal of Old Files/Records' => ['Records Unit', 'Supply Unit', 'Accounting Unit'],
    ];

    // username => [display name, role, department name or null]
    private const USERS = [
        'admin' => ['Admin User', 'admin', null],
        'records.unit' => ['Records Officer', 'officer', 'Records Unit'],
        'cash.unit' => ['Cash Unit Staff', 'staff', 'Cash Unit'],
        'personnel.unit' => ['Personnel Unit Staff', 'staff', 'Personnel Unit'],
    ];

    // Per-process cache of generated keypairs (username => [public b64, wrapped private b64]); Argon2id is slow
    private static array $keyCache = [];

    /**
     * Run the safety guard against the live configuration, then return the database.
     */
    public static function guardedDb(): Database
    {
        // Check the same values the connection is about to use, before connecting
        $config = require BASE_PATH . '/src/Common/Config/app.config.php';
        TestGuard::assertSafe((string) $config['app']['env'], (string) $config['database']['dbname']);

        return Database::getInstance();
    }

    /**
     * Drop every table in the test database and recreate the schema from database.sql.
     */
    public static function reset(): void
    {
        $conn = self::guardedDb()->getConnection();

        // Drop every existing table, including any left behind by older schemas
        $conn->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $conn->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $conn->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
        $conn->exec('SET FOREIGN_KEY_CHECKS = 1');

        // Recreate the schema
        self::runSqlFile(BASE_PATH . '/database.sql');
    }

    /**
     * Run a SQL script (database.sql, a migration) statement by statement on the guarded test connection.
     * Returns the notices the script raised.
     *
     * @return string[]
     */
    public static function runSqlFile(string $path): array
    {
        return SqlScriptRunner::runFile(self::guardedDb()->getConnection(), $path);
    }

    /**
     * Insert departments, purposes and the baseline users. Returns the id maps.
     */
    public static function seedBaseline(): array
    {
        $db = self::guardedDb();
        $conn = $db->getConnection();
        $fx = ['users' => [], 'departments' => [], 'purposes' => []];

        // Departments
        foreach (self::DEPARTMENTS as $name) {
            $db->query('INSERT INTO departments (name, created_at, updated_at) VALUES (:n, NOW(), NOW())', [':n' => $name]);
            $fx['departments'][$name] = (int) $conn->lastInsertId();
        }

        // Official purposes with their suggested routes
        foreach (self::PURPOSES as $name => $route) {
            $db->query("INSERT INTO purposes (name, is_official, requirements, suggested_route, created_at, updated_at) VALUES (:n, 1, '[]', :r, NOW(), NOW())", [
                ':n' => $name,
                ':r' => json_encode($route),
            ]);
            $fx['purposes'][$name] = (int) $conn->lastInsertId();
        }

        // The catch-all non-official purpose
        $db->query("INSERT INTO purposes (name, is_official, requirements, suggested_route, created_at, updated_at) VALUES ('Others', 0, '[]', '[]', NOW(), NOW())");
        $fx['purposes']['Others'] = (int) $conn->lastInsertId();

        // Users, each with a PIN-wrapped Ed25519 key and an open key-history period
        foreach (self::USERS as $username => [$name, $role, $deptName]) {
            $departmentId = $deptName ? $fx['departments'][$deptName] : null;
            $fx['users'][$username] = self::insertUser($db, $username, $name, $role, $departmentId);
        }

        return $fx;
    }

    /**
     * Add a staff account (PIN-wrapped key, open key-history period) to a department. Returns the user id.
     * The username is stored in users.email.
     */
    public static function addStaff(string $username, string $displayName, int $departmentId): int
    {
        return self::insertUser(self::guardedDb(), $username, $displayName, 'staff', $departmentId);
    }

    /**
     * Insert one user row and its open key-history period; shared by seedBaseline() and addStaff().
     */
    private static function insertUser(Database $db, string $username, string $name, string $role, ?int $departmentId): int
    {
        [$pub, $priv] = self::keyFor($username);
        $db->query('INSERT INTO users (name, email, password, public_key, private_key, security_key_set_at, department_id, role, created_at, updated_at) VALUES (:name, :email, :pw, :pub, :priv, NOW(), :dept, :role, NOW(), NOW())', [
            ':name' => $name,
            ':email' => $username,
            ':pw' => self::PASSWORD_HASH,
            ':pub' => $pub,
            ':priv' => $priv,
            ':dept' => $departmentId,
            ':role' => $role,
        ]);
        $userId = (int) $db->getConnection()->lastInsertId();

        $db->query("INSERT INTO user_public_key_histories (user_id, public_key, activated_at, created_at, updated_at) VALUES (:u, :pub, '2000-01-01 00:00:00', NOW(), NOW())", [
            ':u' => $userId,
            ':pub' => $pub,
        ]);

        return $userId;
    }

    /**
     * Build (once per process) the public key and the 112-byte wrapped private key for a user.
     * Format matches SecurityKeyController: base64(salt16 || iv16 || AES-256-CBC(secret key)).
     */
    private static function keyFor(string $username): array
    {
        // Reuse the cached key so a reset never changes a user's identity within one run
        if (!isset(self::$keyCache[$username])) {
            $keypair = sodium_crypto_sign_keypair();
            $secretKey = sodium_crypto_sign_secretkey($keypair);

            // Derive the wrapping key from the PIN with Argon2id and encrypt the secret key
            $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $key = sodium_crypto_pwhash(
                32,
                self::PIN,
                $salt,
                SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
            );
            $iv = random_bytes(16);
            $encrypted = openssl_encrypt($secretKey, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

            self::$keyCache[$username] = [
                base64_encode(sodium_crypto_sign_publickey($keypair)),
                base64_encode($salt . $iv . $encrypted),
            ];
        }

        return self::$keyCache[$username];
    }
}
