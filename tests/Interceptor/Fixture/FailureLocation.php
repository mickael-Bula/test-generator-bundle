<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor\Fixture;

use Mika\TestGeneratorBundle\Interceptor\Support\PhpUnitFailureLocator;
use Mika\TestGeneratorBundle\Interceptor\Support\RepoMapProvider;
use Mika\TestGeneratorBundle\Resolver\CoveredClassReader;
use Mika\TestGeneratorBundle\Service\TestSnapshotStore;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Dossier temporaire où un intercepteur retrouve, par un vrai PhpUnitFailureLocator, le test cité dans un rapport.
 */
final readonly class FailureLocation
{
    public string $testFile;
    private string $dir;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/mika_interceptor_' . bin2hex(random_bytes(6));
        $this->testFile = $this->dir . '/SampleDynamicTest.php';
        (new Filesystem())->mkdir([$this->dir . '/src', $this->dir . '/snapshots']);
    }

    public function write(string $testCode): void
    {
        (new Filesystem())->dumpFile($this->testFile, $testCode);
    }

    public function locator(): PhpUnitFailureLocator
    {
        return new PhpUnitFailureLocator(
            new RepoMapProvider($this->dir . '/src', new ArrayAdapter()),
            new TestSnapshotStore($this->dir . '/snapshots'),
            new CoveredClassReader(),
        );
    }

    public function remove(): void
    {
        (new Filesystem())->remove($this->dir);
    }
}
