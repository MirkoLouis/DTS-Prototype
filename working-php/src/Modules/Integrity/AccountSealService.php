<?php

namespace App\Modules\Integrity;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Common\Security\IntegrityKey;
use App\Modules\System\SystemAuditService;

/**
 * Part of the Trust Builder: keyed seals (HMAC-SHA256 under APP_INTEGRITY_KEY) over accounts and signing-key periods.
 *
 * Roles, sign-in passwords and public keys live in the database the log entries are meant to be checked against. The seals
 * stop someone who can only write to the database from making themselves an administrator or planting a signing key.
 * They are enforced once scripts/seal-accounts.php has sealed the existing accounts, which is recorded in the system audit
 * log; until then an account without a seal is accepted. See documentation/CHAIN_SEAL.md, "Accounts and signing keys".
 */
class AccountSealService
{
    // System audit log event that anchors "the accounts of this database are sealed" outside the database
    public const SEALED_EVENT = 'accounts_sealed';

    // What a user of a changed account sees
    public const REFUSAL = 'This account was changed outside the system. Ask the administrator to check it.';

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    // The columns each seal covers, in order (NULL stays null)
    private const ACCOUNT_FIELDS = ['id', 'name', 'email', 'role', 'department_id', 'deactivated_at', 'password', 'public_key', 'private_key', 'security_key_set_at'];
    private const KEY_FIELDS = ['id', 'user_id', 'public_key', 'activated_at', 'deactivated_at'];

    /**
     * Whether an account may be used: its seal verifies, or the accounts of this database were never sealed.
     *
     * @param array $account the full users row
     */
    public static function accountIsTrusted(array $account): bool
    {
        return self::isTrusted(self::accountSeal(...), $account, 'account_seal');
    }

    /**
     * Whether a key period may verify signatures (same rule as accountIsTrusted).
     *
     * @param array $period the full user_public_key_histories row
     */
    public static function keyPeriodIsTrusted(array $period): bool
    {
        return self::isTrusted(self::keySeal(...), $period, 'seal');
    }

    /**
     * Run a change of one account or its keys, then seal the result, in one transaction.
     *
     * The rows are locked and must be trusted first, so a legitimate change never seals someone else's edit.
     *
     * @param callable|null $record writes the change's audit event; it gets what $write returned. It runs after the sealing,
     *                              because the audit log is a file: an event written before a failed seal would stay
     * @throws \DomainException when the account or one of its key periods was changed outside the application
     */
    public static function change(int $userId, callable $write, ?callable $record = null): void
    {
        self::inTransaction(function () use ($userId, $write, $record) {
            [$accounts, $periods] = self::rows($userId);
            foreach ($accounts as $account) {
                if (!self::accountIsTrusted($account)) {
                    throw new \DomainException(self::REFUSAL);
                }
            }
            foreach ($periods as $period) {
                if (!self::keyPeriodIsTrusted($period)) {
                    throw new \DomainException(self::REFUSAL);
                }
            }
            $result = $write();
            self::seal($userId);
            if ($record !== null) {
                $record($result);
            }
        });
    }

    /**
     * Seal one account and its key periods as they are now. The caller must know the rows are right: a new account, or one just reviewed.
     */
    public static function seal(int $userId): void
    {
        // Without a key nothing can be sealed, and document actions are refused anyway
        if (IntegrityKey::isConfigured()) {
            // Read and sealed in one transaction, so a change made in between is not sealed with the old values
            self::inTransaction(fn () => self::write(...self::rows($userId)));
        }
    }

    /**
     * Seal every account and key period as they are now and record it, which starts the enforcement.
     *
     * With $onlyMissing only rows without a seal are sealed (after restoring a backup from before the seals), nothing is recorded.
     *
     * @return int number of accounts sealed
     * @throws \RuntimeException when the sealing cannot be recorded, so nothing is enforced yet: run it again
     */
    public static function sealAll(bool $onlyMissing = false): int
    {
        IntegrityKey::require();
        $sealed = 0;
        self::inTransaction(function () use ($onlyMissing, &$sealed) {
            [$accounts, $periods] = self::rows(null);
            if ($onlyMissing) {
                $accounts = array_filter($accounts, fn ($row) => (string) $row['account_seal'] === '');
                $periods = array_filter($periods, fn ($row) => (string) $row['seal'] === '');
            }
            self::write($accounts, $periods);
            $sealed = count($accounts);
        });
        if (!$onlyMissing) {
            SystemAuditService::recordOrFail(self::SEALED_EVENT, ['database' => self::databaseName(), 'accounts' => $sealed]);
        }

        return $sealed;
    }

    /**
     * Whether a backup was made before this database's accounts were first sealed, so its missing seals are expected.
     *
     * @param array|null $manifest the backup's manifest; null for a backup from before manifests, which is older than the seals
     */
    public static function predatesSealing(?array $manifest): bool
    {
        $sealed = SystemAuditService::lookup(self::SEALED_EVENT, ['database' => self::databaseName()]);
        if (!IntegrityKey::isConfigured() || !$sealed['verified'] || !$sealed['found']) {
            return false;
        }
        $madeAt = $manifest === null ? 0 : strtotime((string) ($manifest['created_at'] ?? ''));

        return $madeAt !== false && $madeAt < strtotime((string) $sealed['ts']);
    }

    /**
     * The accounts and key periods that fail their seal, for the Integrity Check and the script.
     *
     * @return array{enforced: bool, accounts: string[], keys: string[]} usernames; both lists are empty while nothing is enforced
     */
    public static function audit(): array
    {
        [$accounts, $periods] = self::rows(null, false);
        $usernames = array_column($accounts, 'email', 'id');

        return [
            'enforced' => self::isEnforced(),
            'accounts' => array_column(array_filter($accounts, fn ($row) => !self::accountIsTrusted($row)), 'email'),
            'keys' => array_values(array_map(
                fn ($row) => (string) ($usernames[$row['user_id']] ?? $row['user_id']),
                array_filter($periods, fn ($row) => !self::keyPeriodIsTrusted($row))
            )),
        ];
    }

    /**
     * Whether the accounts of this database are recorded as sealed (decided outside the database, like the document seals).
     *
     * An audit log that does not verify counts as sealed: a damaged line may be the one that recorded it.
     */
    public static function isEnforced(): bool
    {
        if (!IntegrityKey::isConfigured()) {
            return false;
        }
        $answer = SystemAuditService::lookup(self::SEALED_EVENT, ['database' => self::databaseName()]);

        return !$answer['verified'] || $answer['found'];
    }

    /**
     * The valid-seal test, falling back to "not enforced yet"; the audit log is read only for a row that fails.
     */
    private static function isTrusted(callable $sealOf, array $row, string $column): bool
    {
        $stored = (string) ($row[$column] ?? '');
        if ($stored !== '' && IntegrityKey::isConfigured() && hash_equals($sealOf($row), $stored)) {
            return true;
        }

        return !self::isEnforced();
    }

    private static function accountSeal(array $account): string
    {
        return self::hmac('account-seal-v1', self::ACCOUNT_FIELDS, $account);
    }

    private static function keySeal(array $period): string
    {
        return self::hmac('key-seal-v1', self::KEY_FIELDS, $period);
    }

    /**
     * HMAC over a marker and the named columns, each as text or null.
     */
    private static function hmac(string $marker, array $fields, array $row): string
    {
        $values = array_map(fn ($field) => $row[$field] === null ? null : (string) $row[$field], $fields);

        return IntegrityKey::hmac(json_encode([$marker, ...$values], self::JSON_FLAGS));
    }

    /**
     * The accounts and key periods of one user, or of everyone, locked for the transaction unless told otherwise.
     *
     * @return array{0: array, 1: array}
     */
    private static function rows(?int $userId, bool $lock = true): array
    {
        $db = Database::getInstance();
        $suffix = $lock ? ' FOR UPDATE' : '';
        $params = $userId === null ? [] : [$userId];

        return [
            $db->query('SELECT * FROM users' . ($userId === null ? '' : ' WHERE id = ?') . ' ORDER BY id' . $suffix, $params)->fetchAll(),
            $db->query('SELECT * FROM user_public_key_histories' . ($userId === null ? '' : ' WHERE user_id = ?') . ' ORDER BY id' . $suffix, $params)->fetchAll(),
        ];
    }

    /**
     * Store the seals of the given rows.
     */
    private static function write(array $accounts, array $periods): void
    {
        // updated_at and the other columns stay as they are
        $db = Database::getInstance();
        foreach ($accounts as $account) {
            $db->query('UPDATE users SET account_seal = ? WHERE id = ?', [self::accountSeal($account), $account['id']]);
        }
        foreach ($periods as $period) {
            $db->query('UPDATE user_public_key_histories SET seal = ? WHERE id = ?', [self::keySeal($period), $period['id']]);
        }
    }

    /**
     * Run the callback in the caller's transaction, or in one of its own.
     */
    private static function inTransaction(callable $callback): void
    {
        $connection = Database::getInstance()->getConnection();
        if ($connection->inTransaction()) {
            $callback();
            return;
        }
        $connection->beginTransaction();
        try {
            $callback();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }

    private static function databaseName(): string
    {
        return (string) Config::get('database', 'dbname', '');
    }
}
