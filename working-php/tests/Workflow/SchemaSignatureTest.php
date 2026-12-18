<?php

namespace Tests\Workflow;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SchemaSignature;
use Tests\Support\TestDatabase;
use Tests\TestCase;

/**
 * SchemaSignature reads a schema's structure and reports each difference by table and object name.
 * It runs on the test database only; the difference cases edit copies of the returned array.
 */
class SchemaSignatureTest extends TestCase
{
    // The signature of the test database
    private function signature(): array
    {
        $name = (string) TestDatabase::guardedDb()->query('SELECT DATABASE()')->fetchColumn();

        return SchemaSignature::of($name);
    }

    // The position of the user foreign key in document_logs' foreign key rows (the table also has an unnamed one, sorted first)
    private static function userKey(array $signature): int
    {
        return array_search('fk_document_logs_user', array_column($signature['document_logs']['foreign_keys'], 'CONSTRAINT_NAME'), true);
    }

    // A schema compared with itself has no differences, and the signature covers the table-level and object-level parts
    public function test_identical_schemas_have_no_differences(): void
    {
        $signature = $this->signature();

        $this->assertSame([], SchemaSignature::differences($signature, $signature));
        $this->assertSame(['table', 'columns', 'indexes', 'foreign_keys', 'triggers'], array_keys($signature['documents']));
        $this->assertArrayHasKey('ENGINE', $signature['documents']['table']);
        $this->assertSame('RESTRICT', $signature['document_logs']['foreign_keys'][self::userKey($signature)]['DELETE_RULE'] ?? null);
        $this->assertArrayHasKey('UPDATE_RULE', $signature['document_logs']['foreign_keys'][self::userKey($signature)]);
    }

    /**
     * Each change to a copy of the signature, with the message that names it (reference first, tested schema second).
     *
     * @return array<string, array{callable, string}>
     */
    public static function changes(): array
    {
        return [
            'column dropped' => [function (array $s): array {
                $s['documents']['columns'] = array_values(array_filter($s['documents']['columns'], fn($c) => $c['COLUMN_NAME'] !== 'version'));
                return $s;
            }, 'documents: column version is missing'],
            'column type changed' => [function (array $s): array {
                foreach ($s['documents']['columns'] as &$column) {
                    if ($column['COLUMN_NAME'] === 'title') {
                        $column['COLUMN_TYPE'] = 'text';
                    }
                }
                return $s;
            }, 'documents: column title differs (COLUMN_TYPE: varchar(255) / text)'],
            'index dropped' => [function (array $s): array {
                $s['departments']['indexes'] = array_values(array_filter($s['departments']['indexes'], fn($i) => $i['INDEX_NAME'] !== 'uq_departments_name'));
                return $s;
            }, 'departments: index uq_departments_name is missing'],
            'foreign key delete rule changed' => [function (array $s): array {
                $s['document_logs']['foreign_keys'][self::userKey($s)]['DELETE_RULE'] = 'CASCADE';
                return $s;
            }, 'document_logs: foreign key '],
            'foreign key update rule changed' => [function (array $s): array {
                $s['document_logs']['foreign_keys'][self::userKey($s)]['UPDATE_RULE'] = 'SET NULL';
                return $s;
            }, '(UPDATE_RULE: '],
            'table engine changed' => [function (array $s): array {
                $s['documents']['table']['ENGINE'] = 'MyISAM';
                return $s;
            }, 'documents: table differs (ENGINE: InnoDB / MyISAM)'],
            'table collation changed' => [function (array $s): array {
                $s['documents']['table']['TABLE_COLLATION'] = 'latin1_swedish_ci';
                return $s;
            }, 'documents: table differs (TABLE_COLLATION: utf8mb4_'],
            'table dropped' => [function (array $s): array {
                unset($s['worker_schedule']);
                return $s;
            }, 'worker_schedule: table is missing'],
            'trigger added' => [function (array $s): array {
                $s['documents']['triggers'][] = ['TRIGGER_NAME' => 'trg_extra', 'EVENT_MANIPULATION' => 'INSERT', 'ACTION_TIMING' => 'BEFORE', 'EVENT_OBJECT_TABLE' => 'documents', 'ACTION_STATEMENT' => 'SET NEW.version = 1'];
                return $s;
            }, 'documents: trigger trg_extra is unexpected'],
        ];
    }

    // Each change is reported once, naming table, object and (for a change) both values; the reverse direction reports it as unexpected
    #[DataProvider('changes')]
    public function test_each_difference_is_named(callable $change, string $expectedPart): void
    {
        $reference = $this->signature();
        $changed = $change($reference);

        $differences = SchemaSignature::differences($reference, $changed);

        $this->assertCount(1, $differences, implode("\n", $differences));
        $this->assertStringContainsString($expectedPart, $differences[0]);
    }

    // A foreign key difference names the table, the key and both rules
    public function test_foreign_key_difference_names_the_key_and_both_rules(): void
    {
        $reference = $this->signature();
        $changed = $reference;
        $changed['document_logs']['foreign_keys'][self::userKey($changed)]['DELETE_RULE'] = 'CASCADE';

        $this->assertSame(
            ['document_logs: foreign key fk_document_logs_user differs (DELETE_RULE: RESTRICT / CASCADE)'],
            SchemaSignature::differences($reference, $changed)
        );
    }

    // Something present only in the tested schema is reported as unexpected
    public function test_extra_objects_are_reported_as_unexpected(): void
    {
        $reference = $this->signature();
        $changed = $reference;
        unset($changed['documents']['columns'][0]);
        $changed['documents']['columns'] = array_values($changed['documents']['columns']);

        $this->assertSame(['documents: column id is unexpected'], SchemaSignature::differences($changed, $reference));
        $this->assertSame(['documents: column id is missing'], SchemaSignature::differences($reference, $changed));
    }

    // An unknown schema is refused with its name and the missing privilege as a possible cause
    public function test_an_unknown_schema_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/no_such_schema_test.*privilege/s');
        SchemaSignature::of('no_such_schema_test');
    }

    // The schema name is matched exactly, never as a pattern: a wildcard finds no schema
    public function test_a_schema_name_is_not_a_pattern(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/privilege/');
        SchemaSignature::of('%');
    }
}
