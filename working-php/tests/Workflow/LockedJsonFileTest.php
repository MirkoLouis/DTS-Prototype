<?php

namespace Tests\Workflow;

use App\Common\Config\Config;
use App\Common\Utils\LockedJsonFile;
use Tests\TestCase;

/**
 * LockedJsonFile reads and changes a JSON file under a lock, so concurrent writers never lose each other's changes.
 */
class LockedJsonFileTest extends TestCase
{
    private string $path;

    /**
     * Start from no file.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->path = Config::testPath('cache/locked-json-file-test.json');
        @unlink($this->path);
    }

    /**
     * Remove the test file.
     */
    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    /**
     * A missing file reads as null; change() creates it; returning null from the callback leaves the file as it was.
     */
    public function test_read_and_change(): void
    {
        $this->assertNull(LockedJsonFile::read($this->path));

        LockedJsonFile::change($this->path, fn (?array $data) => ['n' => 1, 'seen' => $data]);
        $this->assertSame(['n' => 1, 'seen' => null], LockedJsonFile::read($this->path));

        LockedJsonFile::change($this->path, fn (?array $data) => null);
        $this->assertSame(['n' => 1, 'seen' => null], LockedJsonFile::read($this->path));

        LockedJsonFile::write($this->path, ['replaced' => true]);
        $this->assertSame(['replaced' => true], LockedJsonFile::read($this->path));
    }

    /**
     * Text that is not a JSON object reads as null.
     */
    public function test_unreadable_contents_read_as_null(): void
    {
        file_put_contents($this->path, '{half');
        $this->assertNull(LockedJsonFile::read($this->path));
    }

    /**
     * Two processes incrementing the same counter 200 times each end at 400: no read-modify-write is lost.
     */
    public function test_concurrent_changes_are_not_lost(): void
    {
        $code = 'require ' . var_export(BASE_PATH . '/vendor/autoload.php', true) . ';'
            . 'for ($i = 0; $i < 200; $i++) { App\Common\Utils\LockedJsonFile::change($argv[1], fn ($d) => ["n" => ($d["n"] ?? 0) + 1]); }';
        $processes = [];
        for ($worker = 0; $worker < 2; $worker++) {
            $processes[] = proc_open([PHP_BINARY, '-r', $code, '--', $this->path], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outputs[] = $pipes;
        }
        foreach ($processes as $index => $process) {
            $stderr = stream_get_contents($outputs[$index][2]);
            stream_get_contents($outputs[$index][1]);
            $this->assertSame(0, proc_close($process), "worker {$index} failed: {$stderr}");
        }

        $this->assertSame(['n' => 400], LockedJsonFile::read($this->path));
    }
}
