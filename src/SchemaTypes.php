<?php

declare(strict_types=1);

namespace LombokClarion\Persistence;

/**
 * Driver-aware column-type vocabulary (finding LK-D07) — the thin layer on
 * top of SchemaBuilder's existing driver()/grammar() plumbing. Before this
 * class, every dual-dialect migration hand-wrote each type four times
 * (`BIGSERIAL` vs `INTEGER PRIMARY KEY AUTOINCREMENT`, `TIMESTAMPTZ` vs
 * `TEXT`, `BYTEA` vs `BLOB`, `BOOLEAN` vs `TINYINT(1)`), and ±20 tables of
 * hand-maintained variants meant drift was a matter of time.
 *
 * Usage inside a migration:
 *
 *   $schema->createTable('audit_log', [
 *       'id'          => $schema->types()->pk(),
 *       'actor'       => 'VARCHAR(32) NOT NULL',
 *       'occurred_at' => $schema->types()->timestampTz(),
 *       'payload'     => $schema->types()->json(),
 *       'body'        => $schema->types()->blob(),
 *   ]);
 *
 * What these are NOT: a schema DSL. They return the same raw column-type
 * fragments migrations have always passed — one mapping per supported
 * driver, pinned by tests. Anything beyond the vocabulary below is still a
 * literal fragment (and still correct: `$schema->types()->timestampTz()
 * . ' NOT NULL'` composes, as does a plain 'TEXT').
 */
final class SchemaTypes
{
    public function __construct(private readonly string $driver)
    {
    }

    /**
     * Surrogate primary key with auto-generation.
     */
    public function pk(): string
    {
        return match (true) {
            $this->isMysql() => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
            $this->isPgsql() => 'BIGSERIAL PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY AUTOINCREMENT', // sqlite
        };
    }

    /**
     * Timezone-aware timestamp column. SQLite has no native tz type — TEXT
     * holding ISO-8601 with offset is the convention (sortable, human-readable).
     */
    public function timestampTz(): string
    {
        return match (true) {
            $this->isMysql() => 'TIMESTAMP',
            $this->isPgsql() => 'TIMESTAMPTZ',
            default => 'TEXT', // sqlite: ISO-8601 with offset, sortable
        };
    }

    /**
     * Binary payload column.
     */
    public function blob(): string
    {
        return match (true) {
            $this->isPgsql() => 'BYTEA',
            $this->isMysql() => 'LONGBLOB',
            default => 'BLOB', // sqlite
        };
    }

    /**
     * Boolean column. SQLite keeps integers (no native bool) — for a hard
     * 0/1 guarantee there, add a table-level CHECK via $constraints, e.g.
     * `['CHECK (' . $schema->quoteColumn('active') . ' IN (0, 1))']` (the
     * caller knows the column name; types() returns TYPE fragments only).
     * Pass the DEFAULT you want: bool(true) applies `DEFAULT 1`/`TRUE`.
     */
    public function bool(?bool $default = null): string
    {
        $type = match (true) {
            $this->isPgsql() => 'BOOLEAN',
            $this->isMysql() => 'TINYINT(1)',
            default => 'INTEGER', // sqlite
        };

        if ($default === null) {
            return $type;
        }

        $literal = match (true) {
            $this->isPgsql() => $default ? 'TRUE' : 'FALSE',
            default => $default ? '1' : '0',
        };

        return "$type DEFAULT $literal";
    }

    /**
     * JSON document column. pgsql gets JSONB (indexable, deduplicated);
     * MySQL ≥5.7 gets JSON (validated); SQLite stores TEXT — SQLite's JSON
     * functions operate on TEXT, so validation is the app's job there.
     */
    public function json(): string
    {
        return match (true) {
            $this->isPgsql() => 'JSONB',
            $this->isMysql() => 'JSON',
            default => 'TEXT', // sqlite
        };
    }

    /**
     * Unbounded text. TEXT everywhere — on pgsql/mysql TEXT is already
     * unbounded; on MySQL use LONGTEXT via blob() if binary is not needed
     * but size is.
     */
    public function text(): string
    {
        return 'TEXT';
    }

    private function isMysql(): bool
    {
        return in_array($this->driver, ['mysql', 'mariadb'], true);
    }

    private function isPgsql(): bool
    {
        return in_array($this->driver, ['pgsql', 'postgres', 'postgresql'], true);
    }
}
