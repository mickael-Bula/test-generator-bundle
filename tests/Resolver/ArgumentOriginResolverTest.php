<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Resolver;

use Mika\TestGeneratorBundle\Parser\TypeErrorInfo;
use Mika\TestGeneratorBundle\Resolver\ArgumentOriginResolver;
use Mika\TestGeneratorBundle\Service\TestSnapshotStore;
use PhpParser\Node\Expr\Variable;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ArgumentOriginResolver::class)]
#[UsesClass(TypeErrorInfo::class)]
#[UsesClass(TestSnapshotStore::class)]
final class ArgumentOriginResolverTest extends TestCase
{
    /** Ligne de l'instruction placée par testCode(). */
    private const CALL_LINE = 7;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/argument_origin_' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[DataProvider('provideCalls')]
    #[Test]
    public function testRetrouveLArgumentALOrigineDeLErreur(string $call, string $param, int $position, string $variable): void
    {
        // ÉTANT DONNÉ un test dont un appel reçoit un argument du mauvais type
        $file = $this->writeTest($call . ';');

        // QUAND on remonte à l'argument désigné par l'erreur
        $origin = $this->resolver()->resolve(self::error($file, $param, $position));

        // ALORS on obtient le test, l'appel et l'expression passée
        self::assertNotNull($origin);
        self::assertSame('testRun', $origin['enclosing']);
        self::assertSame($call, $origin['call']);
        self::assertInstanceOf(Variable::class, $origin['arg']);
        self::assertSame($variable, $origin['arg']->name);
    }

    /**
     * @return iterable<string, array{string, string, int, string}>
     */
    public static function provideCalls(): iterable
    {
        yield 'premier argument' => ['$service->run($order, $user)', 'order', 1, 'order'];
        yield 'second argument' => ['$service->run($order, $user)', 'user', 2, 'user'];
        yield 'argument nommé, ordre inversé' => ['$service->run(user: $someone, order: $something)', 'order', 1, 'something'];
        yield 'appel statique' => ['Service::run($order)', 'order', 1, 'order'];
    }

    #[DataProvider('provideCallsWithoutOrigin')]
    #[Test]
    public function testRenvoieNullQuandAucunArgumentNeCorrespond(string $statement): void
    {
        $file = $this->writeTest($statement);

        self::assertNull($this->resolver()->resolve(self::error($file, 'order', 1)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCallsWithoutOrigin(): iterable
    {
        yield 'callable de première classe' => ['$callback = $service->run(...);'];
        yield 'appel sans argument' => ['$service->run();'];
        yield 'autre méthode' => ['$service->stop($order);'];
        yield 'nom de méthode dynamique' => ['$service->{$run}($order);'];
        yield 'fonction' => ['run($order);'];
    }

    #[Test]
    public function testRenvoieNullQuandLaLigneEstHorsDUneMethode(): void
    {
        $file = $this->writeTest('$service->run($order);');

        self::assertNull($this->resolver()->resolve(self::error($file, 'order', 1, line: 1)));
    }

    #[Test]
    public function testRenvoieNullSansEmplacementDansLErreur(): void
    {
        self::assertNull($this->resolver()->resolve(self::error(null, 'order', 1)));
        self::assertNull($this->resolver()->resolve(self::error($this->writeTest('$service->run($order);'), 'order', 1, line: null)));
    }

    #[Test]
    public function testLitLInstantaneQuandLeTestNExistePlus(): void
    {
        // ÉTANT DONNÉ un test temporaire déjà supprimé, dont il reste l'instantané
        $deleted = $this->dir . '/DeletedDynamicTest.php';
        $snapshots = new TestSnapshotStore($this->dir);
        $snapshots->save($deleted, self::testCode('$service->run($order);'));

        // QUAND on remonte à l'argument
        $origin = $this->resolver()->resolve(self::error($deleted, 'order', 1));

        // ALORS l'instantané a servi de source
        self::assertSame('$service->run($order)', $origin['call'] ?? null);
    }

    #[Test]
    public function testRenvoieNullSansFichierNiInstantane(): void
    {
        self::assertNull($this->resolver()->resolve(self::error($this->dir . '/UnknownDynamicTest.php', 'order', 1)));
    }

    private function resolver(): ArgumentOriginResolver
    {
        return new ArgumentOriginResolver(
            (new ParserFactory())->createForNewestSupportedVersion(),
            new TestSnapshotStore($this->dir),
        );
    }

    private function writeTest(string $statement): string
    {
        $file = $this->dir . '/ServiceDynamicTest.php';
        (new Filesystem())->dumpFile($file, self::testCode($statement));

        return $file;
    }

    private static function error(?string $file, string $param, int $position, ?int $line = self::CALL_LINE): TypeErrorInfo
    {
        return new TypeErrorInfo('App\Service', 'run', $position, $param, 'App\Entity\Order', 'null', $file, $line);
    }

    private static function testCode(string $statement): string
    {
        return <<<PHP
            <?php

            final class ServiceDynamicTest
            {
                public function testRun(): void
                {
                    $statement
                }
            }
            PHP;
    }
}
