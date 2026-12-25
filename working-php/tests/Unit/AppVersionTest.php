<?php

namespace Tests\Unit;

use App\Common\Config\AppVersion;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestFiles;

/**
 * The app version: read from the VERSION file, kept equal to the README badge, compared as numbers.
 */
class AppVersionTest extends TestCase
{
    // The current version is the VERSION file's content, without its line break
    public function test_current_is_the_version_file(): void
    {
        $this->assertSame(trim((string) file_get_contents(BASE_PATH . '/VERSION')), AppVersion::current());
        $this->assertSame('2.7.28', AppVersion::current());
    }

    // The README badge names the same version, so the two cannot drift
    public function test_readme_badge_matches_the_version_file(): void
    {
        $readme = (string) file_get_contents(dirname(BASE_PATH) . '/README.md');
        $this->assertStringContainsString('badge/version-' . AppVersion::current() . '-blue', $readme);
        $this->assertStringContainsString('alt="Version ' . AppVersion::current() . '"', $readme);
    }

    // Surrounding whitespace is ignored; anything but MAJOR.MINOR.PATCH is not a version
    public function test_parse_trims_and_accepts_only_major_minor_patch(): void
    {
        $this->assertSame('2.7.23', AppVersion::parse(" 2.7.23\n"));
        foreach (['2.7', 'v2.7.23', '2.7.23-beta', '2.7.x', '', 'two'] as $bad) {
            $this->assertNull(AppVersion::parse($bad), $bad);
        }
    }

    // 2.10.0 is newer than 2.9.9: the parts are compared as numbers, not as text
    public function test_newer_compares_numbers_not_text(): void
    {
        $this->assertTrue(AppVersion::isNewer('2.10.0', '2.9.9'));
        $this->assertTrue(AppVersion::isNewer('2.7.23', '2.7.22'));
        $this->assertFalse(AppVersion::isNewer('2.7.22', '2.7.22'));
        $this->assertFalse(AppVersion::isNewer('2.7.0', '2.7.22'));
    }

    // A missing file or one that holds no version is refused, naming the path
    public function test_missing_or_invalid_version_file_is_refused(): void
    {
        $dir = TestFiles::dir('app-version');
        file_put_contents("{$dir}/VERSION", "not a version\n");
        foreach (["{$dir}/VERSION", "{$dir}/absent"] as $path) {
            try {
                AppVersion::fromFile($path);
                $this->fail("Accepted {$path}");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($path, $e->getMessage());
            }
        }
    }
}
