<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor\Support;

use Mika\TestGeneratorBundle\Interceptor\Support\RealObjectStubFinder;
use Mika\TestGeneratorBundle\Interceptor\Support\SetUpStubShadowingPreFixer;
use Mika\TestGeneratorBundle\Interceptor\Support\SkippedTestScanner;
use Mika\TestGeneratorBundle\Interceptor\Support\SourceSpan;
use Mika\TestGeneratorBundle\Interceptor\Support\StubOnRealObjectPreFixer;
use Mika\TestGeneratorBundle\Interceptor\Support\SutDependencyUsage;
use Mika\TestGeneratorBundle\Interceptor\Support\SutPropertyFinder;
use Mika\TestGeneratorBundle\Interceptor\Support\TestPreFixerInterface;
use Mika\TestGeneratorBundle\Interceptor\Support\UnskipPublicTestPreFixer;
use Mika\TestGeneratorBundle\Interceptor\Support\VoidAssignmentFinder;
use Mika\TestGeneratorBundle\Interceptor\Support\VoidAssignmentPreFixer;
use Mika\TestGeneratorBundle\Resolver\CoveredClassReader;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Réécriture exacte du code par les correcteurs qui remplacent plusieurs fragments d'un même fichier.
 */
#[CoversClass(VoidAssignmentPreFixer::class)]
#[CoversClass(StubOnRealObjectPreFixer::class)]
#[CoversClass(UnskipPublicTestPreFixer::class)]
#[CoversClass(SetUpStubShadowingPreFixer::class)]
final class SourceRewritingPreFixersTest extends TestCase
{
    private const HEADER = <<<'PHP'
        <?php

        namespace App\Tests\Dynamic;

        use Mika\TestGeneratorBundle\Tests\Interceptor\Fixture\GreetingService;
        use Mika\TestGeneratorBundle\Tests\Interceptor\Fixture\NameProvider;
        use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\Mutable;
        use PHPUnit\Framework\Attributes\CoversClass;
        use PHPUnit\Framework\Attributes\Test;
        use PHPUnit\Framework\MockObject\MockObject;
        use PHPUnit\Framework\TestCase;

        #[CoversClass(GreetingService::class)]
        final class GreetingServiceDynamicTest extends TestCase
        {

        PHP;

    #[DataProvider('provideRewrites')]
    #[Test]
    public function testReecritExactementLeCode(string $fixer, string $error, string $before, string $after): void
    {
        $fixed = $this->fixer($fixer)->fix($error, self::HEADER . $before . "\n}\n");

        self::assertSame(self::HEADER . $after . "\n}\n", $fixed);
    }

    #[DataProvider('provideRewrites')]
    #[Test]
    public function testNeToucheARienSansMotifNiSurUnCodeIllisible(string $fixer, string $error, string $before): void
    {
        self::assertNull($this->fixer($fixer)->fix($error, self::HEADER . "    public function testX(): void {}\n}\n"));
        self::assertNull($this->fixer($fixer)->fix($error, self::HEADER . $before . "\n ???"));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function provideRewrites(): iterable
    {
        yield 'affectation du résultat d’un setter void, deux fois' => [
            'void',
            'TypeError: null given',
            <<<'PHP'
                public function testA(): void
                {
                    $a = (new Mutable())->setLabel('un');
                    $b = (new Mutable())->setLabel('deux');
                }
            PHP,
            <<<'PHP'
                public function testA(): void
                {
                    $a = new Mutable();
                    $a->setLabel('un');
                    $b = new Mutable();
                    $b->setLabel('deux');
                }
            PHP,
        ];

        $mock = '$this->getMockBuilder(\Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\Mutable::class)->onlyMethods([\'getLabel\'])->getMock()';
        yield 'stub sur un objet réel, dans deux tests' => [
            'real',
            'Error: Call to undefined method App\Mutable::method()',
            <<<'PHP'
                public function testA(): void
                {
                    $m = new Mutable();
                    $m->method('getLabel')->willReturn('x');
                }

                public function testB(): void
                {
                    $n = new Mutable();
                    $n->expects(self::once())->method('getLabel')->willReturn('y');
                }
            PHP,
            <<<PHP
                public function testA(): void
                {
                    \$m = $mock;
                    \$m->method('getLabel')->willReturn('x');
                }

                public function testB(): void
                {
                    \$n = $mock;
                    \$n->expects(self::once())->method('getLabel')->willReturn('y');
                }
            PHP,
        ];

        yield 'tests ignorés à tort : la méthode est publique' => [
            'unskip',
            'peu importe',
            <<<'PHP'
                private GreetingService $service;

                public function testA(): void
                {
                    $prefix = 'Bonjour ';
                    self::markTestSkipped('Méthode greet est privée');
                }

                public function testB(): void
                {
                    $this->markTestSkipped('Méthode version est privée');
                }
            PHP,
            <<<'PHP'
                private GreetingService $service;

                public function testA(): void
                {
                    $prefix = 'Bonjour ';
                    $result = $this->service->greet($prefix);
                }

                public function testB(): void
                {
                    $result = $this->service->version();
                }
            PHP,
        ];

        yield 'stub de setUp() masqué : seuls les tests qui en dépendent l’appellent' => [
            'setup',
            'peu importe',
            <<<'PHP'
                private NameProvider&MockObject $names;
                private GreetingService $service;

                protected function setUp(): void
                {
                    $this->names = $this->createMock(NameProvider::class);
                    $this->names->method('name')->willReturn('Ada');
                    $this->service = new GreetingService($this->names);
                }

                public function testOwnStub(): void
                {
                    $this->names->method('name')->willReturn('Bob');
                    self::assertSame('Bob', $this->service->greet(''));
                }

                #[Test]
                public function usesTheProperty(): void
                {
                    self::assertSame('Ada', $this->service->greet(''));
                }

                public function testUsesALocalVariable(): void
                {
                    $local = new GreetingService($this->names);
                    self::assertSame('Ada', $local->greet(''));
                }

                public function testDoesNotReachTheStub(): void
                {
                    self::assertSame(1, $this->service->version());
                }

                public function helper(): void
                {
                    $this->service->greet('');
                }
            PHP,
            <<<'PHP'
                private NameProvider&MockObject $names;
                private GreetingService $service;

                protected function setUp(): void
                {
                    $this->names = $this->createMock(NameProvider::class);
                    $this->service = new GreetingService($this->names);
                }

                private function stubDefaultNamesName(): void
                {
                    $this->names->method('name')->willReturn('Ada');
                }

                public function testOwnStub(): void
                {
                    $this->names->method('name')->willReturn('Bob');
                    self::assertSame('Bob', $this->service->greet(''));
                }

                #[Test]
                public function usesTheProperty(): void
                {
                    $this->stubDefaultNamesName();
                    self::assertSame('Ada', $this->service->greet(''));
                }

                public function testUsesALocalVariable(): void
                {
                    $this->stubDefaultNamesName();
                    $local = new GreetingService($this->names);
                    self::assertSame('Ada', $local->greet(''));
                }

                public function testDoesNotReachTheStub(): void
                {
                    self::assertSame(1, $this->service->version());
                }

                public function helper(): void
                {
                    $this->service->greet('');
                }
            PHP,
        ];
    }

    private function fixer(string $name): TestPreFixerInterface
    {
        $parser = $this->parser();

        return match ($name) {
            'void' => new VoidAssignmentPreFixer($parser, new VoidAssignmentFinder()),
            'real' => new StubOnRealObjectPreFixer(new RealObjectStubFinder($parser)),
            'unskip' => new UnskipPublicTestPreFixer(new SkippedTestScanner($parser), new CoveredClassReader(), $parser, new SutPropertyFinder()),
            'setup' => new SetUpStubShadowingPreFixer(
                $parser,
                new CoveredClassReader(),
                new SutDependencyUsage($parser),
                new SutPropertyFinder(),
                new SourceSpan(),
            ),
            default => throw new \InvalidArgumentException($name),
        };
    }

    private function parser(): Parser
    {
        return (new ParserFactory())->createForNewestSupportedVersion();
    }
}
