<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor\Support;

use Mika\TestGeneratorBundle\Interceptor\Support\FloatPrecisionPreFixer;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(FloatPrecisionPreFixer::class)]
final class FloatPrecisionPreFixerTest extends TestCase
{
    /** Ligne de la première instruction de testPrice() dans le code produit par testCode(). */
    private const FIRST_LINE = 9;

    #[DataProvider('provideFailingAssertions')]
    #[Test]
    public function testUnEcartDePrecisionRemplaceLAssertionParUneTolerance(string $assertion, string $expected): void
    {
        // ÉTANT DONNÉ une assertion qui échoue sur le seul arrondi d'un flottant
        $report = self::report('1.5000000000000002', '1.5');

        // QUAND le correcteur s'applique
        $fixed = $this->fixer()->fix($report, self::testCode($assertion));

        // ALORS l'assertion compare avec une tolérance, le reste du test est intact
        self::assertSame(self::testCode($expected), $fixed);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFailingAssertions(): iterable
    {
        yield 'appel statique' => [
            'self::assertSame(1.5, $price);',
            'self::assertEqualsWithDelta(1.5, $price, 0.000001);',
        ];
        yield 'appel d\'instance' => [
            '$this->assertEquals(1.5, $price);',
            '$this->assertEqualsWithDelta(1.5, $price, 0.000001);',
        ];
        yield 'message conservé en quatrième argument' => [
            'self::assertSame(1.5, $price, \'prix\');',
            'self::assertEqualsWithDelta(1.5, $price, 0.000001, \'prix\');',
        ];
    }

    #[Test]
    public function testUnEcartDePrecisionNeToucheQueLaLigneEnEchec(): void
    {
        // ÉTANT DONNÉ deux assertions flottantes, dont seule la seconde échoue
        $code = self::testCode('self::assertSame(2.5, $total);', 'self::assertSame(1.5, $price);');
        $report = self::report('1.5000000000000002', '1.5', line: self::FIRST_LINE + 1);

        // QUAND le correcteur s'applique
        $fixed = $this->fixer()->fix($report, $code);

        // ALORS la première garde sa comparaison stricte
        self::assertSame(
            self::testCode('self::assertSame(2.5, $total);', 'self::assertEqualsWithDelta(1.5, $price, 0.000001);'),
            $fixed,
        );
    }

    #[Test]
    public function testUnEntierAuLieuDUnFlottantCorrigeTousLesLitterauxFlottantsDuTest(): void
    {
        // ÉTANT DONNÉ `0` reçu pour `0.0` : même valeur, seul le type diffère
        $code = self::testCode(
            'self::assertSame(0.0, $price);',
            'self::assertSame(-2.5, $total);',
            'self::assertSame(\'EUR\', $currency);',
        );

        // QUAND le correcteur s'applique
        $fixed = $this->fixer()->fix(self::report('0', '0.0'), $code);

        // ALORS les autres littéraux flottants du même test sont corrigés, pas la chaîne ni l'autre test
        self::assertSame(
            self::testCode(
                'self::assertEqualsWithDelta(0.0, $price, 0.000001);',
                'self::assertEqualsWithDelta(-2.5, $total, 0.000001);',
                'self::assertSame(\'EUR\', $currency);',
            ),
            $fixed,
        );
    }

    #[DataProvider('provideUntouchedAssertions')]
    #[Test]
    public function testUnAppelQuiNEstPasUneAssertionDEgaliteExploitableResteIntact(string $statement): void
    {
        self::assertNull($this->fixer()->fix(self::report('1.5000000000000002', '1.5'), self::testCode($statement)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUntouchedAssertions(): iterable
    {
        yield 'autre assertion' => ['self::assertGreaterThan(1.5, $price);'];
        yield 'arguments dépliés' => ['self::assertSame(...$arguments);'];
        yield 'second argument déplié' => ['self::assertSame(1.5, ...$arguments);'];
        yield 'callable de première classe' => ['$assert = self::assertSame(...);'];
        yield 'argument manquant' => ['self::assertSame(1.5);'];
        yield 'nom de méthode dynamique' => ['$this->{$assertion}(1.5, $price);'];
        yield 'instanciation' => ['$price = new Price(1.5, 2.5);'];
    }

    #[DataProvider('provideReportsOutOfScope')]
    #[Test]
    public function testUnRapportHorsPerimetreNeChangeRien(string $report): void
    {
        self::assertNull($this->fixer()->fix($report, self::testCode('self::assertSame(1.5, $price);')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideReportsOutOfScope(): iterable
    {
        yield 'vraie différence de valeur' => [self::report('1.6', '1.5')];
        yield 'deux entiers' => [self::report('2', '1')];
        yield 'test absent du code' => [self::report('1.5000000000000002', '1.5', test: 'testUnknown')];
        yield 'aucun échec' => ['OK (1 test, 1 assertion)'];
    }

    #[Test]
    public function testUnCodeInvalideNeChangeRien(): void
    {
        self::assertNull($this->fixer()->fix(self::report('1.5000000000000002', '1.5'), '<?php class {'));
    }

    private function fixer(): FloatPrecisionPreFixer
    {
        return new FloatPrecisionPreFixer((new ParserFactory())->createForNewestSupportedVersion());
    }

    private static function report(string $actual, string $expected, int $line = self::FIRST_LINE, string $test = 'testPrice'): string
    {
        return <<<REPORT
            1) App\Tests\Dynamic\PriceDynamicTest::$test
            Failed asserting that $actual is identical to $expected.

            /app/tests/Dynamic/PriceDynamicTest.php:$line
            REPORT;
    }

    private static function testCode(string ...$statements): string
    {
        $body = implode("\n        ", $statements);

        return <<<PHP
            <?php

            namespace App\Tests\Dynamic;

            final class PriceDynamicTest extends TestCase
            {
                public function testPrice(): void
                {
                    $body
                }

                public function testOther(): void
                {
                    self::assertSame(9.5, \$other);
                }
            }
            PHP;
    }
}
