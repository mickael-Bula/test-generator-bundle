<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor;

use Mika\TestGeneratorBundle\Interceptor\StubShadowingInterceptor;
use Mika\TestGeneratorBundle\Interceptor\Support\PhpUnitFailure;
use Mika\TestGeneratorBundle\Interceptor\Support\PhpUnitFailureLocator;
use Mika\TestGeneratorBundle\Interceptor\Support\RepoMapProvider;
use Mika\TestGeneratorBundle\RepoMap\RepoMap;
use Mika\TestGeneratorBundle\Resolver\CoveredClassReader;
use Mika\TestGeneratorBundle\Service\TestSnapshotStore;
use Mika\TestGeneratorBundle\Tests\Interceptor\Fixture\FailureLocation;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StubShadowingInterceptor::class)]
#[UsesClass(PhpUnitFailure::class)]
#[UsesClass(PhpUnitFailureLocator::class)]
#[UsesClass(RepoMapProvider::class)]
#[UsesClass(RepoMap::class)]
#[UsesClass(CoveredClassReader::class)]
#[UsesClass(TestSnapshotStore::class)]
final class StubShadowingInterceptorTest extends TestCase
{
    #[Test]
    public function testUnStubMasqueParSetUpGardeLeConseilSurSetUp(): void
    {
        // ÉTANT DONNÉ une seule entrée : un stub masqué par celui de setUp()
        $entries = [[
            'kind' => 'setup',
            'text' => '- `testA` : le stub de `repo::find` (ligne 40) est masqué par celui de `setUp()` (ligne 20).'
        ]];

        // QUAND on fabrique l'indice.
        $hint = StubShadowingInterceptor::render($entries);

        // ALORS le conseil sur setUp() est donné, sans le texte des doublons
        self::assertStringContainsString('retire du `setUp()` tout stub', $hint);
        self::assertStringNotContainsString('UNE seule attente', $hint);
        self::assertStringNotContainsString('Ne modifie pas `setUp()`', $hint);
    }

    #[Test]
    public function testUnStubDoubleDansLeTestNeConseillePasDeRetirerLesStubsDeSetUp(): void
    {
        // ÉTANT DONNÉ une seule entrée : une méthode stubée deux fois dans le test
        $entries = [[
            'kind' => 'duplicate',
            'text' => '- `testA` : `repo::findOneBy` est stubé deux fois (lignes 364 puis 376).'
        ]];

        // QUAND on fabrique l'indice.
        $hint = StubShadowingInterceptor::render($entries);

        // ALORS le conseil demande une seule attente avec willReturnCallback et ne parle pas de retirer des stubs de setUp()
        self::assertStringContainsString('UNE seule attente', $hint);
        self::assertStringContainsString('willReturnCallback', $hint);
        self::assertStringContainsString('Ne modifie pas `setUp()`', $hint);
        self::assertStringNotContainsString('retire du `setUp()`', $hint);
        self::assertStringNotContainsString('seul le premier compte', $hint);
    }

    #[Test]
    public function testLesDeuxCasDonnentLesDeuxConseils(): void
    {
        // ÉTANT DONNÉ une entrée de chaque sorte
        $entries = [
            ['kind' => 'setup', 'text' => '- `testA` : masqué'],
            ['kind' => 'duplicate', 'text' => '- `testB` : doublé'],
        ];

        // QUAND on fabrique l'indice.
        $hint = StubShadowingInterceptor::render($entries);

        // ALORS les deux conseils figurent
        self::assertStringContainsString('retire du `setUp()` tout stub', $hint);
        self::assertStringContainsString('UNE seule attente', $hint);
    }

    #[DataProvider('provideShadowedStubs')]
    #[Test]
    public function testUnStubMasqueEstRetrouveDansLeCodeDuTest(string $setUp, string $test, string $expected): void
    {
        // QUAND un test échoue alors qu'une méthode de mock y est stubée deux fois
        $hint = $this->intercept($setUp, $test);

        // ALORS l'indice nomme le stub et ses deux lignes
        self::assertStringContainsString($expected, (string) $hint);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideShadowedStubs(): iterable
    {
        yield 'masqué par setUp()' => [
            '$this->repo->method(\'find\')->willReturn(null);',
            '$this->repo->method(\'find\')->willReturn($order);',
            '`testRun` : le stub de `repo::find` (ligne 12) est masqué par celui de `setUp()` (ligne 7).',
        ];
        yield 'masqué par setUp(), avec expects()' => [
            '$this->repo->method(\'find\')->willReturn(null);',
            '$this->repo->expects(self::once())->method(\'find\')->willReturn($order);',
            '`testRun` : le stub de `repo::find` (ligne 12) est masqué par celui de `setUp()` (ligne 7).',
        ];
        yield 'doublé dans le test' => [
            '',
            "\$this->repo->expects(self::once())->method('find')->with(1);\n        \$this->repo->expects(self::once())->method('find')->with(2);",
            '`testRun` : `repo::find` est stubé deux fois (lignes 12 puis 13).',
        ];
    }

    #[DataProvider('provideIndependentStubs')]
    #[Test]
    public function testDesStubsIndependantsNeDonnentAucunIndice(string $test): void
    {
        self::assertNull($this->intercept('$this->repo->method(\'find\')->willReturn(null);', $test));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideIndependentStubs(): iterable
    {
        yield 'autre méthode' => ['$this->repo->method(\'findAll\')->willReturn([]);'];
        yield 'autre mock' => ['$this->cache->method(\'find\')->willReturn(null);'];
        yield 'mock dans une variable locale' => ['$repo->method(\'find\')->willReturn(null);'];
        yield 'nom de méthode dynamique' => ['$this->repo->method($name)->willReturn(null);'];
        yield 'appel sans argument' => ['$this->repo->method();'];
        yield 'code invalide' => ['$this->repo->method('];
    }

    private function intercept(string $setUp, string $test): ?string
    {
        $location = new FailureLocation();
        try {
            $location->write(<<<PHP
                <?php

                final class SampleDynamicTest extends TestCase
                {
                    protected function setUp(): void
                    {
                        $setUp
                    }

                    public function testRun(): void
                    {
                        $test
                    }
                }
                PHP);
            $report = "1) App\\Tests\\Dynamic\\SampleDynamicTest::testRun\nUndefined array key \"id\"\n\n{$location->testFile}:12\n";
            $interceptor = new StubShadowingInterceptor(
                $location->locator(),
                (new ParserFactory())->createForNewestSupportedVersion(),
            );
            $hint = $interceptor->intercept($report);
            self::assertSame(null !== $hint, $interceptor->supports($report));

            return $hint;
        } finally {
            $location->remove();
        }
    }
}
