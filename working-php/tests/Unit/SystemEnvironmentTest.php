<?php

namespace Tests\Unit;

use App\Modules\Documents\TrackingCodeUtil;
use Tests\Support\SystemEnvironment;
use Tests\Support\SystemTestSettings;
use Tests\Support\TestDatabase;
use Tests\Support\TestFiles;
use Tests\TestCase;

/**
 * The system test's environment check: FPM limits, refusal of test-only hooks and the environment description.
 */
class SystemEnvironmentTest extends TestCase
{
    // A phpinfo excerpt with the two limits in the form "name => local => master"
    private const PHPINFO = "memory_limit => 128M => 128M\nmax_execution_time => 30 => 30\nopcache.memory_limit => 1G => 1G\n";

    // The test settings, built from the synthetic export fixture
    private function settings(): SystemTestSettings
    {
        return SystemTestSettings::fromEnvironment([
            'SYSTEM_EXPORT' => BASE_PATH . '/tests/Fixtures/legacy-routes-system.csv',
            'SYSTEM_COMPARE_DB' => 'deped_dts',
        ], 'deped_dts_test');
    }

    // The limits come out of phpinfo text
    public function test_fpm_limits_are_read_from_phpinfo_text(): void
    {
        $this->assertSame(['memory_limit' => '128M', 'max_execution_time' => '30'], SystemEnvironment::parseFpmLimits(self::PHPINFO));
    }

    // The local value is used when it differs from the master value
    public function test_the_local_value_is_used(): void
    {
        $limits = SystemEnvironment::parseFpmLimits("memory_limit => 256M => 128M\nmax_execution_time => 60 => 30\n");

        $this->assertSame(['memory_limit' => '256M', 'max_execution_time' => '60'], $limits);
    }

    // A limit that is absent from the text is refused by name
    public function test_missing_limit_is_refused(): void
    {
        foreach (['memory_limit', 'max_execution_time'] as $missing) {
            $text = implode("\n", array_filter(explode("\n", self::PHPINFO), fn($line) => !str_starts_with($line, $missing)));
            try {
                SystemEnvironment::parseFpmLimits($text);
                $this->fail("A missing $missing was accepted.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($missing, $e->getMessage());
            }
        }
    }

    // TEST_BASE_URL and every set DTS_TEST_* variable are refused, naming them; unset or empty ones and other variables pass
    public function test_test_only_variables_and_external_server_are_refused(): void
    {
        SystemEnvironment::assertNoTestHooks(['PATH' => '/usr/bin', 'TEST_BASE_URL' => '', 'DTS_TEST_INTEGRITY_KEY' => '', 'DTS_TESTING' => 'x']);

        try {
            SystemEnvironment::assertNoTestHooks(['TEST_BASE_URL' => 'http://x', 'DTS_TEST_FORCE_DUPLICATE' => '1', 'DTS_TEST_NO_BACKUP_PASSWORD' => '']);
            $this->fail('Test-only variables were accepted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('TEST_BASE_URL', $e->getMessage());
            $this->assertStringContainsString('DTS_TEST_FORCE_DUPLICATE', $e->getMessage());
            $this->assertStringNotContainsString('DTS_TEST_NO_BACKUP_PASSWORD', $e->getMessage());
        }
    }

    // The in-process tracking-code override is removed, so generate() no longer returns the forced code
    public function test_the_tracking_code_override_is_removed(): void
    {
        TrackingCodeUtil::setTestOverride(fn() => 'DEPED-AAAAAAAAAA');
        $this->assertSame('DEPED-AAAAAAAAAA', TrackingCodeUtil::generate());

        SystemEnvironment::removeInProcessOverrides();

        $this->assertNotSame('DEPED-AAAAAAAAAA', TrackingCodeUtil::generate());
    }

    // The binary is looked up as php-fpm<major.minor> in the given folders, in order
    public function test_the_fpm_binary_is_found_in_the_given_folders(): void
    {
        $empty = TestFiles::dir('fpm-empty');
        $present = TestFiles::dir('fpm-present');
        file_put_contents("$present/php-fpm9.9", "#!/bin/sh\n");
        chmod("$present/php-fpm9.9", 0755);

        $this->assertSame("$present/php-fpm9.9", SystemEnvironment::findFpmBinary('9.9', [$empty, $present]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/php-fpm9\.9/');
        SystemEnvironment::findFpmBinary('9.9', [$empty]);
    }

    // A binary that fails is reported with its stderr
    public function test_a_failing_binary_reports_its_stderr(): void
    {
        $dir = TestFiles::dir('fpm-fail');
        file_put_contents("$dir/fake", "#!/bin/sh\necho 'cannot open configuration' >&2\nexit 3\n");
        chmod("$dir/fake", 0755);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/cannot open configuration/');
        SystemEnvironment::runBinary("$dir/fake", ['-i']);
    }

    // A binary's output is returned when it succeeds, and its arguments are passed as given
    public function test_a_binary_is_run_with_an_argument_array(): void
    {
        $dir = TestFiles::dir('fpm-ok');
        file_put_contents("$dir/fake", "#!/bin/sh\necho \"args: \$1\"\n");
        chmod("$dir/fake", 0755);

        $this->assertSame("args: a b;c\n", SystemEnvironment::runBinary("$dir/fake", ['a b;c']));
    }

    // The description names the known differences and the versions, and leaks no path, credential or section name
    public function test_description_lists_the_known_differences(): void
    {
        $settings = $this->settings();
        $comparison = ['compared_with' => 'deped_dts', 'status' => 'different', 'differences' => ['documents: column version is missing'], 'error' => null];

        $description = SystemEnvironment::describe($settings, ['memory_limit' => '128M', 'max_execution_time' => '30'], $comparison);

        $this->assertSame(['server', 'database_name', 'integrity_keys', 'pin_cache', 'rate_limit'], array_keys($description['known_differences']));
        $this->assertSame(PHP_VERSION, $description['php']['cli']['version']);
        $this->assertNotSame('', $description['mysql']['version']);
        foreach (['sql_mode', 'transaction_isolation', 'time_zone'] as $key) {
            $this->assertArrayHasKey($key, $description['mysql']);
        }
        $this->assertSame(['memory_limit' => '128M', 'max_execution_time' => '30'], $description['fpm_limits']);
        $this->assertSame($comparison, $description['schema']);
        $this->assertSame('legacy-routes-system.csv', $description['settings']['export_file']);
        $this->assertArrayHasKey('git', $description);

        $json = json_encode($description, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(dirname($settings->exportPath), $json);
        foreach (['password', 'secret'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $json);
        }
        foreach ($this->sectionNamesOfFixture() as $name) {
            $this->assertStringNotContainsString($name, $json);
        }
    }

    // A failed comparison still gives a complete description with the error recorded
    public function test_a_failed_comparison_still_gives_a_complete_description(): void
    {
        $settings = SystemTestSettings::fromEnvironment([
            'SYSTEM_EXPORT' => BASE_PATH . '/tests/Fixtures/legacy-routes-system.csv',
            'SYSTEM_COMPARE_DB' => 'no_such_schema',
        ], 'deped_dts_test');

        $description = SystemEnvironment::describe($settings, ['memory_limit' => '128M', 'max_execution_time' => '30']);

        $this->assertSame('error', $description['schema']['status']);
        $this->assertStringContainsString('no_such_schema', $description['schema']['error']);
        $this->assertSame([], $description['schema']['differences']);
        $this->assertArrayHasKey('mysql', $description);
        $this->assertArrayHasKey('known_differences', $description);
    }

    // The comparison reports equal for a schema compared with itself (the test database, the only one these tests read)
    public function test_a_schema_equal_to_the_reference_is_reported_equal(): void
    {
        $name = (string) TestDatabase::guardedDb()->query('SELECT DATABASE()')->fetchColumn();

        $comparison = SystemEnvironment::compareSchemas($name, $name);

        $this->assertSame(['compared_with' => $name, 'status' => 'equal', 'differences' => [], 'error' => null], $comparison);
    }

    // The section names of the fixture export
    private function sectionNamesOfFixture(): array
    {
        $names = [];
        foreach (\App\Research\RouteReplay::readCsv(BASE_PATH . '/tests/Fixtures/legacy-routes-system.csv') as $row) {
            foreach (['route_fromsection', 'route_tosection'] as $column) {
                $names[$row[$column] ?? ''] = true;
            }
        }
        unset($names['']);
        $this->assertNotEmpty($names);

        return array_keys($names);
    }
}
