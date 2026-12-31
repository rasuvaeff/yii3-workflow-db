<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WorkflowDb;

/**
 * Reads the driver's own answer to "was it the idempotency index?".
 *
 * Looking the key up again cannot tell. Under REPEATABLE READ, the default of
 * MySQL and MariaDB, the lookup does not see the row of the rival that has just
 * won; and after another failure it may find the row this very transaction has
 * written.
 *
 * @internal
 */
final readonly class IdempotencyViolation
{
    private const int MYSQL_DUPLICATE_ENTRY = 1062;
    private const int SQLITE_CONSTRAINT = 19;
    private const string PGSQL_UNIQUE_VIOLATION = '23505';

    /** PostgreSQL cuts longer identifiers. */
    private const int PGSQL_IDENTIFIER_BYTES = 63;

    private function __construct() {}

    /**
     * @param string $index word characters only, see {@see WorkflowTransitionsTableName}
     * @param array<array-key, mixed>|null $errorInfo `PDOException::$errorInfo`: SQLSTATE, driver code, message
     *
     * @return bool|null null when the answer does not settle it: another unique
     *                   index, one with another name, or another database
     */
    public static function check(string $driver, string $index, ?array $errorInfo): ?bool
    {
        $message = $errorInfo[2] ?? null;

        if (!isset($errorInfo[0], $errorInfo[1]) || !\is_string($message)) {
            return null;
        }

        return match ($driver) {
            'mysql' => $errorInfo[1] === self::MYSQL_DUPLICATE_ENTRY
                // the entry with the caller's values comes first; the wording follows lc_messages
                ? self::matches('/\'(?:[^\']*\.)?' . $index . '\'[^\']*\z/', $message)
                : false,
            'pgsql' => $errorInfo[0] === self::PGSQL_UNIQUE_VIOLATION
                // the wording and the quotes follow lc_messages; the caller's values are on the next line
                ? self::matches('/\A.*\b' . substr($index, 0, self::PGSQL_IDENTIFIER_BYTES) . '\b/', $message)
                : false,
            'sqlite' => $errorInfo[1] === self::SQLITE_CONSTRAINT && str_starts_with($message, 'UNIQUE constraint failed: ')
                ? self::matches('/ (\w+)\.workflow, \1\.subject_id, \1\.idempotency_key\z/', $message)
                : false,
            default => null,
        };
    }

    /**
     * @param non-empty-string $pattern
     */
    private static function matches(string $pattern, string $message): ?bool
    {
        return preg_match($pattern, $message) === 1 ? true : null;
    }
}
