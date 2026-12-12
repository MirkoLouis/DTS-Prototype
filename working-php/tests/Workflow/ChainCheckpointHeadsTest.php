<?php

namespace Tests\Workflow;

use App\Modules\Integrity\Jobs\ChainCheckpointJob;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * ChainCheckpointJob::latestIntactHeads() gives the newest checkpoint's heads only when the file still verifies.
 */
class ChainCheckpointHeadsTest extends TestCase
{
    /**
     * Start without checkpoints.
     */
    protected function setUp(): void
    {
        parent::setUp();
        foreach (glob(ChainCheckpointJob::directory() . '/*') ?: [] as $file) {
            unlink($file);
        }
    }

    /**
     * The heads written by create() come back with the checkpoint time.
     */
    public function test_returns_the_heads_of_the_newest_checkpoint(): void
    {
        $document = Fixtures::submit();
        $path = (new ChainCheckpointJob())->create();
        $written = json_decode((string) file_get_contents($path), true);

        $heads = (new ChainCheckpointJob())->latestIntactHeads();

        $this->assertSame(['created_at' => $written['created_at'], 'heads' => $written['heads']], $heads);
        $this->assertArrayHasKey((string) $document['id'], $heads['heads']);
    }

    /**
     * Without any checkpoint there is nothing to compare against.
     */
    public function test_null_without_a_checkpoint(): void
    {
        $this->assertNull((new ChainCheckpointJob())->latestIntactHeads());
    }

    /**
     * An edited checkpoint file is not trusted.
     */
    public function test_null_when_the_newest_checkpoint_was_edited(): void
    {
        Fixtures::submit();
        $path = (new ChainCheckpointJob())->create();
        $checkpoint = json_decode((string) file_get_contents($path), true);
        $checkpoint['root'] = str_repeat('0', 64);
        file_put_contents($path, json_encode($checkpoint));

        $this->assertNull((new ChainCheckpointJob())->latestIntactHeads());
    }
}
