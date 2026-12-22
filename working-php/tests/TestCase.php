<?php

namespace Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Tests\Support\TestDatabase;

/**
 * Base class: every test starts from a freshly rebuilt, seeded test database.
 */
abstract class TestCase extends BaseTestCase
{
    // ['users' => [username => id], 'departments' => [name => id], 'purposes' => [name => id]]
    protected array $fx = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Empty the isolated test response cache so no stale page is served
        foreach (glob(\App\Common\Middleware\CacheMiddleware::cacheDir() . '/*') ?: [] as $cached) {
            @unlink($cached);
        }

        // The system audit log lives outside the database and holds the "database sealed" record: every test starts without it
        @unlink(\App\Modules\System\SystemAuditService::path());

        // So do the chain-head journal, the checkpoints and the used job numbers, which describe the previous test's documents
        @unlink(\App\Modules\Integrity\ChainHeadJournal::path());
        foreach (glob(\App\Modules\Integrity\Jobs\ChainCheckpointJob::directory() . '/*') ?: [] as $checkpoint) {
            @unlink($checkpoint);
        }

        // Rebuild the schema and seed the baseline rows
        TestDatabase::reset();
        $this->fx = TestDatabase::seedBaseline();
    }
}
