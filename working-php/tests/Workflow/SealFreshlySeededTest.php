<?php

namespace Tests\Workflow;

use App\Common\Config\Config;
use App\Common\Database\Database;
use App\Modules\Integrity\ChainSealService;
use App\Modules\System\SystemAuditService;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * ChainSealService::sealFreshlySeeded() seals data a seeder has just written, even when the system audit
 * log already records the database as sealed (the 2026-12-12 incident: the reseed sealed nothing).
 */
class SealFreshlySeededTest extends TestCase
{
    /**
     * Unsealed documents on a database recorded as sealed are all sealed, with nothing left for review.
     */
    public function test_seals_everything_on_a_database_recorded_as_sealed(): void
    {
        $this->seededUnsealedDocuments();
        SystemAuditService::record(ChainSealService::SEALED_EVENT, ['database' => (string) Config::get('database', 'dbname')]);
        $this->assertTrue(ChainSealService::databaseIsSealed());

        $stats = ChainSealService::sealFreshlySeeded();

        $this->assertSame(3, $stats['documents_sealed']);
        $this->assertSame([], $stats['seal_missing']);
        $this->assertSame([], $stats['refused']);
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM document_logs WHERE seal IS NULL OR seal = ''"));
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM documents WHERE chain_seal IS NULL OR chain_seal = ''"));
    }

    /**
     * A document without any log entry has nothing to seal and must not make the check fail.
     */
    public function test_document_without_logs_is_not_counted(): void
    {
        $this->seededUnsealedDocuments();
        $purposeId = Database::getInstance()->query('SELECT id FROM purposes ORDER BY id LIMIT 1')->fetch()['id'];
        Database::getInstance()->query(
            "INSERT INTO documents (tracking_code, title, purpose_id, status, created_at, updated_at) VALUES ('DEPED-NOLOGS0001', 'No logs', :purpose, 'pending', NOW(), NOW())",
            [':purpose' => $purposeId]
        );

        $stats = ChainSealService::sealFreshlySeeded();

        $this->assertSame(3, $stats['documents_sealed']);
    }

    /**
     * Three documents in different states with every seal removed, as a seeder leaves them before sealing.
     */
    private function seededUnsealedDocuments(): void
    {
        foreach (['completed', 'in_transit', 'declined'] as $status) {
            $document = Fixtures::submit();
            Fixtures::advanceTo($document['id'], $status, ['Cash Unit']);
        }
        Database::getInstance()->query('UPDATE document_logs SET seal = NULL');
        Database::getInstance()->query('UPDATE documents SET chain_seal = NULL');
    }

    /**
     * The single integer a COUNT query returns.
     */
    private function countRows(string $sql): int
    {
        return (int) Database::getInstance()->query($sql)->fetchColumn();
    }
}
