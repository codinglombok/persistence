<?php

declare(strict_types=1);

namespace LombokClarion\Persistence;

use LombokClarion\Persistence\Exceptions\QueryException;

/**
 * Environment variables → a validated server DSN. ONE source of truth for
 * the env contract, consumed by BOTH boot paths (bootstrap/externals.php)
 * and `doctor` — so the two verdicts can never disagree about what
 * DB_DRIVER=mysql means (finding D7: externals.php used to ignore DB_DRIVER
 * entirely while doctor printed "[OK] DB_DRIVER=mysql" for a setting that
 * never reached the runtime).
 *
 * Contract (all read from the process environment / .env):
 *
 *   DB_DRIVER    sqlite (default) | mysql | mariadb | pgsql
 *   DB_HOST      default 127.0.0.1
 *   DB_PORT      default 3306 (mysql/mariadb), 5432 (pgsql)
 *   DB_DATABASE  REQUIRED for server drivers — the error names the fix
 *                (`CREATE DATABASE ... CHARACTER SET utf8mb4`)
 *   DB_USERNAME  default null (driver default)
 *   DB_PASSWORD  default "" — an EMPTY password is preserved, not collapsed
 *                into "unset": Laragon's default root has no password, and
 *                that must keep working with zero configuration
 *   DB_CHARSET   default utf8mb4 on mysql/mariadb (omitted on pgsql)
 *   DB_DSN       full DSN override — wins over every discrete variable
 *                (escape hatch for unix sockets and managed databases)
 *
 * Validation: values that land INSIDE the DSN (host, port, database,
 * charset) are rejected when they contain ";", "=" or whitespace. A DSN is
 * not SQL and not a bound parameter — ";" and "=" are exactly how extra DSN
 * attributes get smuggled in. Everything is additionally bounded by the
 * strict Identifier-style patterns where a stricter shape applies (ports
 * are digits).
 *
 * This class NEVER opens a connection — unit-testable without a server,
 * which is the point: the DSN contract is pinned in tests, and only the
 * final `new PDO()` (with its formatted failure message in externals.php)
 * needs a real server.
 */
final class EnvConnection
{
    /** Drivers with a central server; anything else must be handled by the caller. */
    public const SERVER_DRIVERS = ['mysql', 'mariadb', 'pgsql'];

    /** Environment variables this class reads. */
    public const ENV_KEYS = [
        'DB_DRIVER', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME',
        'DB_PASSWORD', 'DB_CHARSET', 'DB_DSN',
    ];

    /**
     * @param string|false ...$env getenv() results keyed by name (false = unset)
     */
    private function __construct(
        public readonly string $driver,
        public readonly string $dsn,
        public readonly ?string $username,
        public readonly string $password,
        public readonly string $requiredExtension,
    ) {
    }

    /**
     * The PDO extension each driver requires, mapped from ONE place and
     * consumed by boot AND doctor.
     */
    public static function requiredExtension(string $driver): string
    {
        return match (strtolower($driver)) {
            'sqlite' => 'pdo_sqlite',
            'mysql', 'mariadb' => 'pdo_mysql',
            'pgsql', 'postgres', 'postgresql' => 'pdo_pgsql',
            default => throw new QueryException(sprintf(
                'Unknown DB_DRIVER "%s". Supported: sqlite (default), mysql, mariadb, pgsql.',
                $driver
            )),
        };
    }

    /**
     * Build the connection spec for a SERVER driver from getenv() results.
     * SQLite has no server and no DSN contract to validate — the caller
     * (externals.php) keeps its sqlite branch.
     *
     * @param array<string, string|false> $env
     */
    public static function forDriver(string $driver, array $env): self
    {
        $driver = strtolower(trim($driver));

        if (!in_array($driver, self::SERVER_DRIVERS, true)) {
            throw new QueryException(sprintf(
                'EnvConnection::forDriver() is for server drivers (%s); "%s" must be handled by the caller. ' .
                'Did you mean to configure DB_DRIVER=%s in .env? Supported values: sqlite (default), mysql, mariadb, pgsql.',
                implode(', ', self::SERVER_DRIVERS),
                $driver === '' ? '(empty)' : $driver,
                $driver === '' ? 'sqlite' : $driver
            ));
        }

        // A full DSN override wins over every discrete variable — the escape
        // hatch for unix sockets, managed databases, and anything a future
        // driver option needs before this class learns about it.
        $fullDsn = self::value($env, 'DB_DSN');
        if ($fullDsn !== null) {
            return new self(
                $driver,
                self::requirePrefix($driver, $fullDsn),
                self::value($env, 'DB_USERNAME'),
                self::value($env, 'DB_PASSWORD') ?? '',
                self::requiredExtension($driver)
            );
        }

        $host = self::dsnPart($env, 'DB_HOST', '127.0.0.1');
        $port = self::port($env, $driver === 'pgsql' ? '5432' : '3306');
        $database = self::dsnPart($env, 'DB_DATABASE', '', required: true);

        $username = self::value($env, 'DB_USERNAME');
        // Empty string is PRESERVED: Laragon's default root has no password.
        // Collapsing "" into "unset" would turn a working Laragon install
        // into a mystery "authentication failed".
        $password = self::value($env, 'DB_PASSWORD') ?? '';

        $prefix = $driver === 'pgsql' ? 'pgsql' : 'mysql';

        if ($driver === 'pgsql') {
            $dsn = "pgsql:host=$host;port=$port;dbname=$database";
        } else {
            $charset = self::dsnPart($env, 'DB_CHARSET', 'utf8mb4');
            $dsn = "mysql:host=$host;port=$port;dbname=$database;charset=$charset";
        }

        return new self($driver, $dsn, $username, $password, self::requiredExtension($driver));
    }

    /**
     * Read the whole contract from the real process environment. SQLite is
     * NOT an error here only because the caller needs the driver name to
     * pick its branch — use isServerDriver() to branch.
     *
     * @return array<string, string|false>
     */
    public static function environment(): array
    {
        $env = [];
        foreach (self::ENV_KEYS as $key) {
            $env[$key] = getenv($key);
        }

        return $env;
    }

    public static function driverFrom(array $env): string
    {
        return strtolower(trim((string) ($env['DB_DRIVER'] ?? '') ?: 'sqlite'));
    }

    public static function isServerDriver(string $driver): bool
    {
        return in_array(strtolower(trim($driver)), self::SERVER_DRIVERS, true);
    }

    /**
     * DSN without the database name — the "is the SERVER reachable" probe
     * (finding D7: a dead server and a missing database are two different
     * problems with two different fixes, so doctor asks them as two
     * different questions). Best-effort strip of every `;dbname=...` /
     * `;database=...` attribute.
     */
    public function serverDsn(): string
    {
        return (string) preg_replace('/;(dbname|database)=[^;]*/i', '', $this->dsn);
    }

    /**
     * @param array<string, string|false> $env
     */
    private static function value(array $env, string $key): ?string
    {
        $raw = $env[$key] ?? false;

        return $raw === false ? null : $raw;
    }

    /**
     * @param array<string, string|false> $env
     */
    private static function dsnPart(array $env, string $key, string $default, bool $required = false): string
    {
        $raw = self::value($env, $key) ?? $default;

        if (trim($raw) === '') {
            if (!$required) {
                return $default;
            }

            $charset = $key === 'DB_DATABASE' && self::value($env, 'DB_DRIVER') !== 'pgsql'
                ? ' CHARACTER SET utf8mb4'
                : '';

            throw new QueryException(sprintf(
                'DB_DATABASE is required for server drivers (got none). Create the database first, e.g.: '
                . 'CREATE DATABASE laragon_app%s — then set DB_DATABASE=<name> in .env. '
                . 'Laragon: open the database tool from the tray menu, or run the statement in any SQL client.',
                $charset
            ));
        }

        if (preg_match('/[;=\s]/', $raw) === 1) {
            throw new QueryException(sprintf(
                'Refusing %s value: ";", "=" and whitespace cannot appear in a DSN component — they are '
                . 'how extra DSN attributes get smuggled in. Got %d characters starting with "%s".',
                $key,
                strlen($raw),
                substr($raw, 0, 1)
            ));
        }

        return $raw;
    }

    /**
     * @param array<string, string|false> $env
     */
    private static function port(array $env, string $default): string
    {
        $raw = self::value($env, 'DB_PORT');

        if ($raw === null || trim($raw) === '') {
            return $default; // 3306 for the mysql family, 5432 for pgsql.
        }

        if (preg_match('/^[0-9]{1,5}$/', $raw) !== 1 || (int) $raw < 1 || (int) $raw > 65535) {
            throw new QueryException(sprintf(
                'DB_PORT must be a number between 1 and 65535, got "%s".',
                $raw
            ));
        }

        return $raw;
    }

    private static function requirePrefix(string $driver, string $dsn): string
    {
        $prefix = $driver === 'pgsql' ? 'pgsql' : 'mysql';

        if (!str_starts_with($dsn, $prefix . ':')) {
            throw new QueryException(sprintf(
                'DB_DSN must start with "%s:" when DB_DRIVER=%s (got "%s"). A DSN for one driver will not '
                . 'open under another — if this is intentional, change DB_DRIVER to match the DSN prefix.',
                $prefix,
                $driver,
                substr($dsn, 0, 12)
            ));
        }

        return $dsn;
    }
}
