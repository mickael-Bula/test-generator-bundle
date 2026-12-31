<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Resolver;

use Mika\TestGeneratorBundle\Resolver\TestDatabaseResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * La console du projet hôte est remplacée par un script qui affiche ses arguments : aucune base n'est touchée.
 */
#[CoversClass(TestDatabaseResolver::class)]
final class TestDatabaseResolverTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/database_resolver_' . bin2hex(random_bytes(6));
        (new Filesystem())->dumpFile(
            $this->projectDir . '/bin/console',
            '<?php echo implode(" ", array_slice($argv, 1)), "|", getenv("APP_ENV");',
        );
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    #[DataProvider('provideStrategies')]
    #[Test]
    public function testChaqueStrategieLanceSaCommandeDoctrine(string $strategy, string $expected): void
    {
        $process = $this->resolver()->handleDoctrineCommands($strategy, $this->projectDir, ['APP_ENV' => 'test']);

        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        self::assertSame($expected . '|test', $process->getOutput());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideStrategies(): iterable
    {
        yield 'création de la base' => ['database:create', 'doctrine:database:create --env=test --if-not-exists'];
        yield 'migrations' => ['migrations:migrate', 'doctrine:migrations:migrate --env=test --no-interaction'];
        yield 'schéma' => ['schema:create', 'doctrine:schema:create --env=test'];
    }

    #[Test]
    public function testUneStrategieInconnueEstRefusee(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Commande Doctrine inconnue : "database:drop"');

        $this->resolver()->handleDoctrineCommands('database:drop', $this->projectDir, []);
    }

    private function resolver(): TestDatabaseResolver
    {
        return new TestDatabaseResolver($this->createMock(KernelInterface::class));
    }
}
