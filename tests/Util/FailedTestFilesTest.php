<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Util;

use Mika\TestGeneratorBundle\Util\FailedTestFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(FailedTestFiles::class)]
final class FailedTestFilesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/failed_files_' . bin2hex(random_bytes(6));
        foreach ([
            '2026-03-01_10-00-00_Foo_FailedTest.php',
            '2026-02-01_10-00-00_Foo_FailedTestV2.php',
            '2026-01-01_10-00-00_Bar_FailedTestV2.php',
            '2026-03-01_10-00-00_Foo_FailedTest.log',
            '2026-02-01_10-00-00_Foo_FailedTestV2.fixed.php',
        ] as $name) {
            (new Filesystem())->dumpFile($this->dir . '/' . $name, '');
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[Test]
    public function testLesDeuxSuffixesSontLusDuPlusAncienAuPlusRecent(): void
    {
        self::assertSame([
            '2026-01-01_10-00-00_Bar_FailedTestV2.php',
            '2026-02-01_10-00-00_Foo_FailedTestV2.php',
            '2026-03-01_10-00-00_Foo_FailedTest.php',
        ], array_map('basename', FailedTestFiles::find($this->dir . '/')));
    }

    #[Test]
    public function testLaRecherchePeutViserUneClasse(): void
    {
        self::assertSame([
            '2026-02-01_10-00-00_Foo_FailedTestV2.php',
            '2026-03-01_10-00-00_Foo_FailedTest.php',
        ], array_map('basename', FailedTestFiles::find($this->dir, 'Foo')));
    }
}
