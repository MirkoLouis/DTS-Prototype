<?php

namespace Tests\Workflow;

use App\Common\Database\Database;
use App\Modules\Integrity\ChainSealService;
use App\Modules\Integrity\DigitalSignatureService;
use Tests\TestCase;

/**
 * Reseeding a database the system audit log already records as sealed seals everything the seeder writes
 * (the 2026-12-12 incident: the second seed sealed nothing and every entry showed as an invalid seal).
 */
class SeederSealedDatabaseTest extends TestCase
{
    /**
     * The seeder's keys are memoized by the process; later tests reuse the baseline keys, so leave the cache empty.
     */
    protected function tearDown(): void
    {
        DigitalSignatureService::clearKeyCache();
        parent::tearDown();
    }

    /**
     * The first seed records the database as sealed; the second seed must still seal all it writes.
     */
    public function test_second_seed_on_a_sealed_database_seals_everything(): void
    {
        [$firstExit, $firstOutput] = $this->runFastSeed(20);
        $this->assertSame(0, $firstExit, $firstOutput);
        $this->assertTrue(ChainSealService::databaseIsSealed(), 'The first seed did not record the database as sealed; the second run would prove nothing');

        [$secondExit, $secondOutput] = $this->runFastSeed(20);
        $this->assertSame(0, $secondExit, $secondOutput);

        $this->assertSame(20, $this->countRows('SELECT COUNT(*) FROM documents'));
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM document_logs WHERE seal IS NULL OR seal = ''"));
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM documents WHERE chain_seal IS NULL OR chain_seal = ''"));
        $this->assertStringContainsString('Sealed 20 documents', $secondOutput);
    }

    /**
     * Run the real fast seeder against the test database; returns the exit code and combined output.
     */
    private function runFastSeed(int $documents): array
    {
        $command = [PHP_BINARY, BASE_PATH . '/scripts/seeders/fast-seed.php', (string) $documents];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH, array_merge(getenv(), ['APP_ENV' => 'testing']));
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout . $stderr];
    }

    /**
     * The single integer a COUNT query returns.
     */
    private function countRows(string $sql): int
    {
        return (int) Database::getInstance()->query($sql)->fetchColumn();
    }
}
