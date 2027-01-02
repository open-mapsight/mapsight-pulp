<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PackageLicenseTest extends TestCase
{
    public static function packages(): array
    {
        $packages = [];
        foreach (glob(__DIR__ . '/../packages/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $packages[basename($directory)] = [$directory];
        }

        return $packages;
    }

    #[DataProvider('packages')]
    public function testPackageShipsRootLicense(string $directory): void
    {
        $this->assertFileEquals(__DIR__ . '/../LICENSE', $directory . '/LICENSE');
    }

    #[DataProvider('packages')]
    public function testPackageArchiveKeepsLicense(string $directory): void
    {
        $composer = json_decode((string) file_get_contents($directory . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $exclude = $composer['archive']['exclude'] ?? [];

        $this->assertTrue(
            $exclude === [] || in_array('!/LICENSE', $exclude, true),
            'archive.exclude in ' . basename($directory) . '/composer.json must keep "!/LICENSE".',
        );
    }
}
