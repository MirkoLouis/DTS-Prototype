<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTestSettings;

/**
 * The system test's settings: required values, defaults and refusal of invalid input.
 */
class SystemTestSettingsTest extends TestCase
{
    private const TEST_DATABASE = 'deped_dts_test';

    // A complete valid environment; the export is a fixture that exists
    private function valid(array $overrides = []): array
    {
        return array_merge([
            'SYSTEM_EXPORT' => BASE_PATH . '/tests/Fixtures/legacy-routes-system.csv',
            'SYSTEM_COMPARE_DB' => 'deped_dts',
        ], $overrides);
    }

    // Only the two required settings give 100 documents and seed 1
    public function test_defaults_are_100_documents_and_seed_1(): void
    {
        $settings = SystemTestSettings::fromEnvironment($this->valid(), self::TEST_DATABASE);
        $this->assertSame(BASE_PATH . '/tests/Fixtures/legacy-routes-system.csv', $settings->exportPath);
        $this->assertSame('deped_dts', $settings->compareDatabase);
        $this->assertSame(100, $settings->documents);
        $this->assertSame(1, $settings->seed);
    }

    // An empty optional setting counts as unset
    public function test_empty_optional_settings_use_the_defaults(): void
    {
        $settings = SystemTestSettings::fromEnvironment($this->valid(['SYSTEM_DOCS' => '', 'SYSTEM_SEED' => '']), self::TEST_DATABASE);
        $this->assertSame(100, $settings->documents);
        $this->assertSame(1, $settings->seed);
    }

    // Valid numbers are read as given, including seed 0
    public function test_valid_numbers_are_read(): void
    {
        $settings = SystemTestSettings::fromEnvironment($this->valid(['SYSTEM_DOCS' => '7', 'SYSTEM_SEED' => '0']), self::TEST_DATABASE);
        $this->assertSame(7, $settings->documents);
        $this->assertSame(0, $settings->seed);
    }

    // A missing or empty required setting is refused and named
    #[DataProvider('requiredSettings')]
    public function test_missing_or_empty_required_setting_is_refused_by_name(string $name): void
    {
        foreach ([null, ''] as $value) {
            $env = $this->valid();
            $value === null ? $env = array_diff_key($env, [$name => 1]) : $env[$name] = $value;
            try {
                SystemTestSettings::fromEnvironment($env, self::TEST_DATABASE);
                $this->fail("$name = " . var_export($value, true) . ' was accepted');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($name, $e->getMessage());
            }
        }
    }

    // The required settings
    public static function requiredSettings(): array
    {
        return [['SYSTEM_EXPORT'], ['SYSTEM_COMPARE_DB']];
    }

    // An export that cannot be read is refused with its path
    public function test_unreadable_export_is_refused_with_its_path(): void
    {
        $path = BASE_PATH . '/tests/Fixtures/no-such-export.csv';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($path);
        SystemTestSettings::fromEnvironment($this->valid(['SYSTEM_EXPORT' => $path]), self::TEST_DATABASE);
    }

    // A present but invalid number is refused with the setting's name, never replaced by the default
    #[DataProvider('invalidNumbers')]
    public function test_invalid_numbers_are_refused_not_defaulted(string $name, string $value): void
    {
        try {
            SystemTestSettings::fromEnvironment($this->valid([$name => $value]), self::TEST_DATABASE);
            $this->fail("$name = '$value' was accepted");
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($name, $e->getMessage());
        }
    }

    // Invalid values for the two numbers
    public static function invalidNumbers(): array
    {
        return [
            ['SYSTEM_DOCS', 'abc'], ['SYSTEM_DOCS', '0'], ['SYSTEM_DOCS', '-5'], ['SYSTEM_DOCS', '1.5'],
            ['SYSTEM_DOCS', ' 10'], ['SYSTEM_DOCS', '99999999999999999999'],
            ['SYSTEM_SEED', 'x'], ['SYSTEM_SEED', '-1'], ['SYSTEM_SEED', '99999999999999999999'],
        ];
    }

    // Comparing the test database with itself would always pass, in any letter case
    public function test_compare_database_must_not_be_the_test_database(): void
    {
        foreach ([self::TEST_DATABASE, strtoupper(self::TEST_DATABASE)] as $name) {
            try {
                SystemTestSettings::fromEnvironment($this->valid(['SYSTEM_COMPARE_DB' => $name]), self::TEST_DATABASE);
                $this->fail("$name was accepted");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('SYSTEM_COMPARE_DB', $e->getMessage());
            }
        }
    }

    // The name ends up in a query, so only word characters are allowed
    #[DataProvider('unsafeNames')]
    public function test_compare_database_name_accepts_only_letters_digits_and_underscore(string $name): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SYSTEM_COMPARE_DB');
        SystemTestSettings::fromEnvironment($this->valid(['SYSTEM_COMPARE_DB' => $name]), self::TEST_DATABASE);
    }

    // Names that must be refused
    public static function unsafeNames(): array
    {
        return [['deped-dts'], ['deped dts'], ["deped_dts'; DROP"], ['deped.dts'], ['`deped`'], ["deped_dts\n"]];
    }
}
