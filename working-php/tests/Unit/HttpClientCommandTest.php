<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\HttpClient;

/**
 * The command that starts the built-in server: ini values come before the server option.
 */
class HttpClientCommandTest extends TestCase
{
    // Each ini value becomes a -d argument ahead of -S
    public function test_ini_values_come_before_the_server_option(): void
    {
        $command = HttpClient::serverCommand(8123, ['memory_limit' => '128M', 'max_execution_time' => '30']);

        $this->assertSame(
            [PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'max_execution_time=30', '-S', '127.0.0.1:8123', '-t', 'public', 'public/index.php'],
            $command
        );
    }

    // Without ini values the command is the one the server has always been started with
    public function test_no_ini_values_gives_todays_command(): void
    {
        $this->assertSame(
            [PHP_BINARY, '-S', '127.0.0.1:8123', '-t', 'public', 'public/index.php'],
            HttpClient::serverCommand(8123, [])
        );
    }

    // Servers with different ini values (in any key order) get different slots; none and the plain call keep today's slots
    public function test_servers_with_different_ini_values_are_not_shared(): void
    {
        $this->assertSame('limited', HttpClient::slotName(true, []));
        $this->assertSame('unlimited', HttpClient::slotName(false, []));
        $a = HttpClient::slotName(false, ['memory_limit' => '128M', 'max_execution_time' => '30']);
        $this->assertSame($a, HttpClient::slotName(false, ['max_execution_time' => '30', 'memory_limit' => '128M']));
        $this->assertNotSame($a, HttpClient::slotName(false, ['memory_limit' => '256M', 'max_execution_time' => '30']));
        $this->assertNotSame($a, HttpClient::slotName(true, ['memory_limit' => '128M', 'max_execution_time' => '30']));
        $this->assertNotSame('unlimited', $a);
    }
}
