<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor;

use Mika\TestGeneratorBundle\Extractor\MethodSource;
use Mika\TestGeneratorBundle\Interceptor\AssertionMismatchInterceptor;
use Mika\TestGeneratorBundle\Interceptor\Support\PhpUnitFailure;
use Mika\TestGeneratorBundle\Interceptor\Support\PhpUnitFailureLocator;
use Mika\TestGeneratorBundle\Interceptor\Support\RepoMapProvider;
use Mika\TestGeneratorBundle\RepoMap\RepoMap;
use Mika\TestGeneratorBundle\Resolver\CoveredClassReader;
use Mika\TestGeneratorBundle\Service\TestSnapshotStore;
use Mika\TestGeneratorBundle\Tests\Interceptor\Fixture\FailureLocation;
use Mika\TestGeneratorBundle\Tests\Interceptor\Fixture\PriceCalculator;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AssertionMismatchInterceptor::class)]
#[UsesClass(MethodSource::class)]
#[UsesClass(PhpUnitFailure::class)]
#[UsesClass(PhpUnitFailureLocator::class)]
#[UsesClass(RepoMapProvider::class)]
#[UsesClass(RepoMap::class)]
#[UsesClass(CoveredClassReader::class)]
#[UsesClass(TestSnapshotStore::class)]
final class AssertionMismatchInterceptorTest extends TestCase
{
    /** Ligne de la première instruction placée par testCode(). */
    private const FIRST_LINE = 8;

    private FailureLocation $location;

    protected function setUp(): void
    {
        $this->location = new FailureLocation();
    }

    protected function tearDown(): void
    {
        $this->location->remove();
    }

    #[Test]
    public function testUnNombreCalculeDeTeteEstSignaleAvecLesDonneesEtLeCodeDuSut(): void
    {
        // ÉTANT DONNÉ un attendu faux, absent des données du test
        $code = self::testCode(
            '$total = $this->calculator->total(8.0, 4);',
            '// ALORS',
            'self::assertSame(40.0, $total);',
        );

        // QUAND l'intercepteur analyse le rapport
        $hint = $this->intercept('32.0 is identical to 40.0', $code, self::FIRST_LINE + 2);

        // ALORS l'indice donne l'assertion sans son commentaire, l'écart, les données et la formule réelle
        self::assertStringContainsString('- `testPrice` (ligne 10) : `self::assertSame(40.0, $total);`', $hint);
        self::assertStringContainsString('obtenu `32.0`, attendu `40.0` (écart 20.00 %)', $hint);
        self::assertStringContainsString("`40.0` n'apparaît dans aucune donnée du test : c'est un résultat calculé de tête.", $hint);
        self::assertStringContainsString('Données numériques du test : 8.0, 4', $hint);
        self::assertStringContainsString('Code réel de `PriceCalculator::total()`', $hint);
        self::assertStringContainsString('return $price * $quantity;', $hint);
        self::assertStringContainsString("Écris l'attendu comme une EXPRESSION", $hint);
        self::assertStringNotContainsString('- Booléen :', $hint);
    }

    #[DataProvider('provideDiagnoses')]
    #[Test]
    public function testLeDiagnosticDependDeLOrigineDeLAttendu(string $failure, string $action, string $assertion, string $diagnosis): void
    {
        $hint = $this->intercept($failure, self::testCode($action, $assertion), self::FIRST_LINE + 1);

        self::assertStringContainsString($diagnosis, $hint);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function provideDiagnoses(): iterable
    {
        yield 'donnée du test recopiée' => [
            '32 matches expected 8',
            '$total = $this->calculator->total(8.0, 4);',
            'self::assertEquals(8, $total);',
            '`8` figure parmi les données du test',
        ];
        yield 'attendu écrit comme une expression' => [
            '32.0 is identical to 12.0',
            '$total = $this->calculator->total(8.0, 4);',
            'self::assertSame(8.0 + 4, $total);',
            "l'attendu est une expression",
        ];
        yield 'aucune donnée numérique' => [
            '0 matches expected 12',
            '$total = $this->calculator->total($price, $quantity);',
            'self::assertEquals(12, $total);',
            'ce test ne fournit aucune donnée numérique',
        ];
    }

    #[Test]
    public function testUnBooleenDonneLaProcedureDesConditions(): void
    {
        $code = self::testCode('$free = $this->calculator->isFree(8.0);', 'self::assertTrue($free);');

        $hint = $this->intercept('false is true', $code, self::FIRST_LINE + 1);

        self::assertStringContainsString('obtenu `false`, attendu `true`', $hint);
        self::assertStringContainsString('Code réel de `PriceCalculator::isFree()`', $hint);
        self::assertStringContainsString('- Booléen :', $hint);
        self::assertStringNotContainsString("Écris l'attendu comme une EXPRESSION", $hint);
    }

    #[Test]
    public function testSeuleLaMethodeDontDependLaCleTesteeEstAjoutee(): void
    {
        $code = self::testCode(
            '$summary = $this->calculator->summary(8.0);',
            'self::assertSame(10.0, $summary[\'gross\']);',
        );

        $hint = $this->intercept('9.6 is identical to 10.0', $code, self::FIRST_LINE + 1);

        self::assertStringContainsString('Code réel de `PriceCalculator::addTax()` (utilisée pour calculer la valeur testée)', $hint);
        self::assertStringNotContainsString('PriceCalculator::describe()', $hint);
    }

    #[Test]
    public function testUneMethodeAppeleeApresLAssertionNEstPasCitee(): void
    {
        $code = self::testCode(
            '$total = $this->calculator->total(8.0, 4);',
            'self::assertSame(40.0, $total);',
            '$this->calculator->isFree(1.0);',
        );

        $hint = $this->intercept('32.0 is identical to 40.0', $code, self::FIRST_LINE + 1);

        self::assertStringContainsString('PriceCalculator::total()', $hint);
        self::assertStringNotContainsString('PriceCalculator::isFree()', $hint);
    }

    #[DataProvider('provideUnreadableTests')]
    #[Test]
    public function testSansCodeExploitableLIndiceSeLimiteAuxValeurs(?string $code): void
    {
        // ÉTANT DONNÉ un test absent, illisible, ou qui ne contient pas la méthode en échec
        // QUAND l'intercepteur analyse le rapport
        $hint = $this->intercept('32.0 is identical to 40.0', $code, self::FIRST_LINE);

        // ALORS les valeurs sont données, sans code du SUT
        self::assertStringContainsString("- `testPrice` (ligne 8)\n  - obtenu `32.0`, attendu `40.0`", $hint);
        self::assertStringNotContainsString('Code réel de', $hint);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function provideUnreadableTests(): iterable
    {
        yield 'fichier absent' => [null];
        yield 'code invalide' => ['<?php final class {'];
        yield 'méthode absente' => [str_replace('testPrice', 'testOther', self::testCode('$this->calculator->total(8.0, 4);'))];
    }

    #[DataProvider('provideReportsOutOfScope')]
    #[Test]
    public function testUnAutreEchecNEstPasPrisEnCharge(string $report): void
    {
        self::assertFalse($this->interceptor()->supports($report));
        self::assertNull($this->interceptor()->intercept($report));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideReportsOutOfScope(): iterable
    {
        yield 'chaînes différentes' => ["1) App\\SampleDynamicTest::testPrice\nFailed asserting that two strings are identical.\n\n/app/SampleDynamicTest.php:8"];
        yield 'exception' => ["1) App\\SampleDynamicTest::testPrice\nTypeError: total(): Argument #1 must be of type float\n\n/app/SampleDynamicTest.php:8"];
        yield 'suite verte' => ['OK (1 test, 1 assertion)'];
    }

    private function intercept(string $failure, ?string $code, int $line): string
    {
        if (null !== $code) {
            $this->location->write($code);
        }
        $report = "1) App\\Tests\\Dynamic\\SampleDynamicTest::testPrice\nFailed asserting that $failure.\n\n{$this->location->testFile}:$line\n";

        self::assertTrue($this->interceptor()->supports($report));

        return (string) $this->interceptor()->intercept($report);
    }

    private function interceptor(): AssertionMismatchInterceptor
    {
        return new AssertionMismatchInterceptor(
            $this->location->locator(),
            (new ParserFactory())->createForNewestSupportedVersion(),
        );
    }

    private static function testCode(string ...$statements): string
    {
        $sut = PriceCalculator::class;
        $body = implode("\n        ", $statements);

        return <<<PHP
            <?php

            #[CoversClass(\\$sut::class)]
            final class SampleDynamicTest extends TestCase
            {
                public function testPrice(): void
                {
                    $body
                }
            }
            PHP;
    }
}
