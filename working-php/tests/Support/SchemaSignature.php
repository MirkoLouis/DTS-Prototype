<?php

namespace Tests\Support;

use App\Common\Database\Database;

/**
 * A schema's structure read from information_schema (metadata only, never rows), and the comparison of two of them.
 */
final class SchemaSignature
{
    // Per part of a table: the key that names an object, and the rows of the part it groups (a multi-column index or key is several rows)
    private const PARTS = [
        'columns' => ['COLUMN_NAME', 'column'],
        'indexes' => ['INDEX_NAME', 'index'],
        'foreign_keys' => ['CONSTRAINT_NAME', 'foreign key'],
        'triggers' => ['TRIGGER_NAME', 'trigger'],
    ];

    /**
     * Everything that defines the schema, per table: engine and collation, columns, indexes, foreign keys and triggers.
     *
     * @return array<string, array<string, mixed>>
     * @throws \RuntimeException when the schema has no visible tables
     */
    public static function of(string $schema): array
    {
        $db = Database::getInstance();
        $tables = $db->query('SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = :s ORDER BY TABLE_NAME', [':s' => $schema])->fetchAll(\PDO::FETCH_ASSOC);
        if ($tables === []) {
            throw new \RuntimeException("Schema `$schema` has no visible tables: it does not exist, or the account lacks the privilege to see its tables in information_schema.");
        }

        $signature = [];
        foreach ($tables as $table) {
            $params = [':s' => $schema, ':t' => $table['TABLE_NAME']];
            $signature[$table['TABLE_NAME']] = [
                'table' => $table,
                'columns' => $db->query('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :s AND TABLE_NAME = :t ORDER BY ORDINAL_POSITION', $params)->fetchAll(\PDO::FETCH_ASSOC),
                'indexes' => $db->query('SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, COLLATION, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = :s AND TABLE_NAME = :t ORDER BY INDEX_NAME, SEQ_IN_INDEX', $params)->fetchAll(\PDO::FETCH_ASSOC),
                'foreign_keys' => $db->query('SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, rc.UPDATE_RULE, rc.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS rc ON rc.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND rc.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND rc.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = :s AND k.TABLE_NAME = :t ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION', $params)->fetchAll(\PDO::FETCH_ASSOC),
                'triggers' => $db->query('SELECT TRIGGER_NAME, EVENT_MANIPULATION, ACTION_TIMING, EVENT_OBJECT_TABLE, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = :s AND EVENT_OBJECT_TABLE = :t ORDER BY TRIGGER_NAME', $params)->fetchAll(\PDO::FETCH_ASSOC),
            ];
        }

        return $signature;
    }

    /**
     * Name every difference between a reference signature and the tested one, by table and object.
     * Columns, indexes, foreign keys and triggers are matched by name, so column order is not compared.
     * A change shows the field with the reference value first and the tested value second.
     *
     * @return list<string>
     */
    public static function differences(array $expected, array $actual): array
    {
        $differences = [];
        foreach (array_diff_key($expected, $actual) as $table => $unused) {
            $differences[] = "$table: table is missing";
        }
        foreach (array_diff_key($actual, $expected) as $table => $unused) {
            $differences[] = "$table: table is unexpected";
        }
        foreach (array_intersect_key($expected, $actual) as $table => $reference) {
            $differences = array_merge($differences, self::tableDifferences($table, $reference, $actual[$table]));
        }

        return $differences;
    }

    /**
     * The differences inside one table that both signatures have.
     *
     * @return list<string>
     */
    private static function tableDifferences(string $table, array $expected, array $actual): array
    {
        $differences = [];
        $changed = self::changedFields($expected['table'], $actual['table']);
        if ($changed !== '') {
            $differences[] = "$table: table differs ($changed)";
        }
        foreach (self::PARTS as $part => [$nameKey, $label]) {
            $differences = array_merge($differences, self::partDifferences($table, $label, self::groupBy($expected[$part], $nameKey), self::groupBy($actual[$part], $nameKey)));
        }

        return $differences;
    }

    /**
     * The differences between two sets of named objects of one kind.
     *
     * @param array<string, list<array>> $expected rows by object name
     * @param array<string, list<array>> $actual
     * @return list<string>
     */
    private static function partDifferences(string $table, string $label, array $expected, array $actual): array
    {
        $differences = [];
        foreach (array_diff_key($expected, $actual) as $name => $unused) {
            $differences[] = "$table: $label $name is missing";
        }
        foreach (array_diff_key($actual, $expected) as $name => $unused) {
            $differences[] = "$table: $label $name is unexpected";
        }
        foreach (array_intersect_key($expected, $actual) as $name => $rows) {
            $changed = self::changedFields(self::joinRows($rows), self::joinRows($actual[$name]));
            if ($changed !== '') {
                $differences[] = "$table: $label $name differs ($changed)";
            }
        }

        return $differences;
    }

    /**
     * Rows grouped by the value of one key.
     *
     * @return array<string, list<array>>
     */
    private static function groupBy(array $rows, string $key): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row[$key]][] = $row;
        }

        return $groups;
    }

    /**
     * One object's rows as a single row: each field holds its values in row order, joined by commas (the columns of an index, say).
     */
    private static function joinRows(array $rows): array
    {
        $joined = [];
        foreach ($rows as $row) {
            foreach ($row as $field => $value) {
                $joined[$field][] = self::text($value);
            }
        }

        return array_map(fn(array $values) => implode(',', $values), $joined);
    }

    /**
     * "FIELD: expected / actual" for each field that differs, joined by commas; empty when none does.
     */
    private static function changedFields(array $expected, array $actual): string
    {
        $changed = [];
        foreach ($expected + $actual as $field => $unused) {
            $before = self::text($expected[$field] ?? null);
            $after = self::text($actual[$field] ?? null);
            if ($before !== $after) {
                $changed[] = "$field: $before / $after";
            }
        }

        return implode(', ', $changed);
    }

    /**
     * A value as text for comparison and messages; null stays distinct from an empty string.
     */
    private static function text(mixed $value): string
    {
        return $value === null ? 'NULL' : (string) $value;
    }
}
