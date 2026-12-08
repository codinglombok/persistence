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
        // Same two seams as every sibling DDL method: the identifier is
        // validated, and the assembled statement goes through TrustedDdl::mark()
        // so the raw-SQL audit (NoRawSqlValuesRule) sees a sanctioned source.
        // This used to inline-concatenate onto exec() directly — the grammar
        // swap from Identifier::quote() to quoteIdentifier() silently lost the
        // sanctioned source and audit:sql started failing CI.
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
