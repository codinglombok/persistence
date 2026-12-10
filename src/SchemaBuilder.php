<?php

declare(strict_types=1);

namespace LombokClarion\Persistence;

use LombokClarion\Persistence\Exceptions\QueryException;
use PDO;

/**
 * DDL statements never take user-supplied values, only identifiers we
 * already validate — there's no value-injection surface here, but column
 * definitions still go through Identifier::validate() for defence in
 * depth (a migration file is trusted code, but a typo shouldn't produce
 * silently-broken SQL either).
 *
 * Every identifier in emitted DDL goes through the ACTIVE DRIVER'S
 * grammar (GrammarFactory::forDriver) — backticks on mysql/mariadb, ANSI
 * double quotes on sqlite/pgsql. Quoting ANSI-style on MySQL is not a
 * style choice: with the default sql_mode (no ANSI_QUOTES) a double-quoted
 * token is a STRING literal, so `CREATE TABLE t ("id" ...)` is a syntax
 * error for every table, every migration (finding D17). sqlite/pgsql
 * output stays byte-identical to the pre-grammar releases because their
 * grammar IS the old ANSI quoting.
 */
final class SchemaBuilder
{
    private readonly Grammar $grammar;

    public function __construct(private readonly PDO $pdo, private readonly string $driver)
    {
        $this->grammar = GrammarFactory::forDriver($driver);
    }

    /**
     * The driver this builder writes DDL for — the same string passed to
     * the constructor ( ConnectionManager::driver($name) ). Migrations use
     * it together with quoteColumn() when they must build a raw fragment
     * themselves.
     */
    public function driver(): string
    {
        return $this->driver;
    }

    /**
     * Run a TRUSTED, driver-specific DDL statement from a migration
     * (finding LK-B04). This is the sanctioned escape hatch for the DDL a
     * vocabulary can never cover: `REVOKE ... ON ... FROM PUBLIC` (append-only
     * hardening), `CREATE TRIGGER`, `CREATE VIEW`, `CREATE POLICY`,
     * `EXCLUDE USING gist`, partial indexes.
     *
     * The gate is the same as every other statement here: the SQL goes
     * through {@see TrustedDdl::mark()} (DDL verbs only — a value-carrying
     * statement cannot be laundered through it) and the caller is migration
     * code, which is trusted by definition. The RULE stays what it has
     * always been: NOTHING user-supplied is ever concatenated into this
     * string — identifiers are quoted by hand with quoteColumn(), values
     * never appear at all.
     *
     * Before this method existed, an append-only REVOKE had to live in a
     * separate deploy-time CLI — spreading one schema decision across two
     * places, exactly the "authored but enforced by nobody" shape the
     * audited path exists to prevent.
     */
    public function execTrustedDdl(string $sql): void
    {
        $this->pdo->exec(TrustedDdl::mark($sql));
    }

    /**
     * Run a TRUSTED, placeholder-bound DML statement from a migration
     * (finding LK-D12) — the data-migration sibling of {@see execTrustedDdl}.
     *
     * Before this existed, the standard enterprise data migration had no
     * sanctioned path: `execTrustedDdl()` correctly REJECTED
     * `INSERT INTO new SELECT …` (a value-carrying statement must not be
     * laundered through a DDL-only hatch), `SchemaBuilder` did not expose
     * its PDO, and `MigrateCommand` did not pass a factories map (finding
     * LK-B03) — so a rebuild-table backfill (`CREATE new` → backfill →
     * `DROP old` → `RENAME`, the SQLite path for ALTER COLUMN) simply
     * could not be expressed in the framework. ERP Fase 5 had to go
     * pure-DDL-with-triggers because its need happened to be expressible
     * that way; a plain backfill would not have been.
     *
     * The RULES, mirroring the DDL hatch:
     *
     *  1. Every dynamic value is a bound placeholder — `:name` or `?` —
     *     via $bindings. Zero string interpolation, so the call site
     *     passes audit:sql / NoRawSqlValuesRule WITHOUT needing a marker:
     *     binding IS the safe path here, not an exception to the audit.
     *  2. Nothing user-supplied enters $sql or $bindings — migration code
     *     is trusted the same way migration DDL is trusted. This hatch
     *     widens what migrations may RUN, not who may run them.
     *  3. Static literals in the SQL itself (e.g. `WHERE direction = 'IN'`)
     *     are fine — they are part of the migration's reviewed code, not
     *     runtime data.
     *
     * Returns the affected row count, so a backfill migration can assert
     * its own progress (`if ($n !== $expected) throw …`).
     *
     * @param array<string|int, mixed> $bindings
     */
    public function statement(string $sql, array $bindings = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bindings);

        return $stmt->rowCount();
    }

    /**
     * Driver-aware column-type vocabulary (finding LK-D07) — a thin layer
     * on top of the driver this class already carries: pk(), timestampTz(),
     * blob(), bool(), json(), text(). See {@see SchemaTypes}.
     */
    public function types(): SchemaTypes
    {
        return new SchemaTypes(strtolower($this->driver));
    }

    /**
     * Driver-aware quoting for identifiers inside HAND-WRITTEN constraint
     * fragments. `key` is a reserved word on MySQL and `UNIQUE (outlet_id, "key")`
     * fails to parse there no matter how SchemaBuilder quotes the rest —
     * the migration itself has to quote the column, driver-aware:
     *
     *   ['UNIQUE (user_id, ' . $schema->quoteColumn('key') . ')']
     *
     * Backticks on mysql/mariadb, double quotes on sqlite/pgsql — never a
     * hardcoded quote character, for the same reason createTable() no
     * longer hardcodes one.
     */
    public function quoteColumn(string $name): string
    {
        return $this->grammar->quoteIdentifier($name);
    }

    /**
     * @param array<string, string> $columns column name => raw column-type SQL fragment (e.g. 'BIGINT PRIMARY KEY')
     * @param list<string> $constraints table-level constraint fragments, e.g. 'PRIMARY KEY (user_id, role_id)'
     *
     * $constraints exists because some facts are about the table rather than any
     * one column — a composite primary key being the common one. They are raw
     * fragments for the same reason $definition is: they are written in migration
     * code, which is trusted, and there is no vocabulary of every constraint every
     * driver supports that would not immediately become a cage. Column NAMES are
     * still validated; nothing here relaxes that.
     */
    public function createTable(string $table, array $columns, array $constraints = []): void
    {
        Identifier::validate($table);
        if ($columns === []) {
            throw new QueryException('createTable() requires at least one column.');
        }

        $parts = [];
        foreach ($columns as $name => $definition) {
            Identifier::validate($name);
            $parts[] = $this->grammar->quoteIdentifier($name) . ' ' . $definition;
        }

        foreach ($constraints as $constraint) {
            if (trim($constraint) === '') {
                throw new QueryException('createTable() was given an empty table constraint.');
            }
            $parts[] = $constraint;
        }

        $sql = sprintf('CREATE TABLE %s (%s)', $this->grammar->quoteIdentifier($table), implode(', ', $parts));
        $this->pdo->exec(TrustedDdl::mark($sql));
    }

    public function dropTable(string $table): void
    {
        Identifier::validate($table);
        // Same two seams as createTable()/addColumn() — identifier validated
        // above, statement assembled with sprintf and passed through
        // TrustedDdl::mark() (DROP is in the verb list). v2.6.1: the bare
        // concatenation form was behavior-identical but violated the file's
        // own audit convention, so `audit:sql packages` flagged it and the
        // framework's CI gate stayed red.
        $sql = sprintf('DROP TABLE IF EXISTS %s', $this->grammar->quoteIdentifier($table));
        $this->pdo->exec(TrustedDdl::mark($sql));
    }

    public function addColumn(string $table, string $column, string $definition): void
    {
        Identifier::validate($table);
        Identifier::validate($column);
        $sql = sprintf(
            'ALTER TABLE %s ADD COLUMN %s %s',
            $this->grammar->quoteIdentifier($table),
            $this->grammar->quoteIdentifier($column),
            $definition
        );
        $this->pdo->exec(TrustedDdl::mark($sql));
    }

    /**
     * Secondary (non-unique by default) index — the piece the Migration
     * contract was missing (U-S1-4). SQLite does not allow a non-unique index
     * inline in CREATE TABLE, so before this method existed a performance
     * index on a downstream column meant raw PDO outside the audited path.
     * Identifiers go through Identifier::validate(), the SQL through
     * TrustedDdl::mark() — the same two seams as addColumn(), symmetric with
     * it on purpose.
     *
     * The index name is derived, not caller-supplied: `<table>_<cols>_idx`,
     * every part already validated. That keeps the surface one identifier
     * class smaller and makes dropIndex() reversible without remembering a
     * name.
     *
     * @param list<string> $columns
     */
    public function createIndex(string $table, array $columns, bool $unique = false): void
    {
        Identifier::validate($table);
        if ($columns === []) {
            throw new \InvalidArgumentException('createIndex() requires at least one column');
        }
        $quoted = [];
        foreach ($columns as $column) {
            Identifier::validate($column);
            $quoted[] = $this->grammar->quoteIdentifier($column);
        }
        $name = $this->indexName($table, $columns);
        $sql = sprintf(
            'CREATE %sINDEX %s ON %s (%s)',
            $unique ? 'UNIQUE ' : '',
            $this->grammar->quoteIdentifier($name),
            $this->grammar->quoteIdentifier($table),
            implode(', ', $quoted)
        );
        $this->pdo->exec(TrustedDdl::mark($sql));
    }

    /** @param list<string> $columns */
    public function dropIndex(string $table, array $columns): void
    {
        Identifier::validate($table);
        foreach ($columns as $column) {
            Identifier::validate($column);
        }
        $name = $this->indexName($table, $columns);
        // MySQL and MariaDB both scope index names to the table AND both
        // require the ON clause; SQLite scopes index names globally, so the
        // table-scoped form is a syntax error there. MariaDB used to fall
        // through to the SQLite form (finding D17.3): `mariadb` is MySQL's
        // sibling in every DDL respect and is now treated as such.
        $sql = in_array(strtolower($this->driver), ['mysql', 'mariadb'], true)
            ? sprintf('DROP INDEX %s ON %s', $this->grammar->quoteIdentifier($name), $this->grammar->quoteIdentifier($table))
            : sprintf('DROP INDEX IF EXISTS %s', $this->grammar->quoteIdentifier($name));
        $this->pdo->exec(TrustedDdl::mark($sql));
    }

    /** @param list<string> $columns */
    private function indexName(string $table, array $columns): string
    {
        $name = $table . '_' . implode('_', $columns) . '_idx';
        Identifier::validate($name);

        return $name;
    }

    /**
     * MySQL DDL is (mostly) non-transactional, so migrations default to
     * NonTransactional behaviour automatically on that driver (§7). An
     * explicit opt-out is required for the rare DDL that does support
     * transactions on MySQL.
     *
     * MariaDB commits DDL implicitly exactly like MySQL — it used to be
     * classified transactional by a `!== 'mysql'` check (finding D17.3),
     * which would have left a migration "rolled back" by a transaction
     * whose DDL had already committed.
     */
    public function migrationsAreTransactionalByDefault(): bool
    {
        return !in_array(strtolower($this->driver), ['mysql', 'mariadb'], true);
    }
}
