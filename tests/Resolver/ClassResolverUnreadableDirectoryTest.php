<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Resolver;

use Mika\TestGeneratorBundle\Resolver\ClassResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * FixTestCommand intercepte cette RuntimeException pour afficher un message au lieu d'une trace.
 */
#[CoversClass(ClassResolver::class)]
final class ClassResolverUnreadableDirectoryTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/class_resolver_' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->projectDir . '/src/Private');
        chmod($this->projectDir . '/src/Private', 0o000);
    }

    protected function tearDown(): void
    {
        chmod($this->projectDir . '/src/Private', 0o700);
        (new Filesystem())->remove($this->projectDir);
    }

    #[Test]
    public function testUnDossierIllisibleLeveUneRuntimeException(): void
    {
        if (is_readable($this->projectDir . '/src/Private')) {
            self::markTestSkipped('Les droits du dossier sont ignorés ici (compte root ou Windows).');
        }

        $this->expectException(\RuntimeException::class);

        (new ClassResolver($this->projectDir))->resolve('UnknownClassForResolver');
    }
}
