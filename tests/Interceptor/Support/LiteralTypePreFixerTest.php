<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor\Support;

use Mika\TestGeneratorBundle\Interceptor\Support\CallArgumentLocator;
use Mika\TestGeneratorBundle\Interceptor\Support\LiteralTypePreFixer;
use Mika\TestGeneratorBundle\Interceptor\Support\ScalarLiteralCoercer;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LiteralTypePreFixer::class)]
#[UsesClass(CallArgumentLocator::class)]
#[UsesClass(ScalarLiteralCoercer::class)]
final class LiteralTypePreFixerTest extends TestCase
{
    /** Ligne de l'instruction placée par testCode(). */
    private const LINE = 7;

    #[DataProvider('provideArguments')]
    #[Test]
    public function testConvertitLArgumentVersLeTypeAttendu(string $statement, string $type, string $expected): void
    {
        self::assertSame(
            self::testCode($expected),
            $this->fixer()->fix(self::argumentError($type), self::testCode($statement)),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideArguments(): iterable
    {
        yield 'entier vers chaîne' => ['$order->setCode(85);', 'string', '$order->setCode(\'85\');'];
        yield 'entier vers chaîne nullable' => ['$order->setCode(85);', '?string', '$order->setCode(\'85\');'];
        yield 'entier vers flottant' => ['$order->setCode(-3);', 'float', '$order->setCode(-3.0);'];
        yield 'chaîne vers entier' => ['$order->setCode(\'12\');', 'int', '$order->setCode(12);'];
        yield 'argument nommé' => ['$order->setCode(strict: true, code: 85);', 'string', '$order->setCode(strict: true, code: \'85\');'];
    }

    #[DataProvider('provideStubs')]
    #[Test]
    public function testConvertitLaValeurRenvoyeeParUnStub(string $statement, string $expected): void
    {
        self::assertSame(
            self::testCode($expected),
            $this->fixer()->fix(self::returnError(), self::testCode($statement)),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideStubs(): iterable
    {
        yield 'stub simple' => [
            '$mock->method(\'total\')->willReturn(85);',
            '$mock->method(\'total\')->willReturn(\'85\');',
        ];
        yield 'attente avec arguments' => [
            '$mock->expects(self::once())->method(\'total\')->with(3)->willReturn(85);',
            '$mock->expects(self::once())->method(\'total\')->with(3)->willReturn(\'85\');',
        ];
    }

    #[DataProvider('provideUnfixableCases')]
    #[Test]
    public function testNeToucheARienSansConversionSure(string $report, string $statement): void
    {
        self::assertNull($this->fixer()->fix($report, self::testCode($statement)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideUnfixableCases(): iterable
    {
        yield 'perte de précision' => [self::argumentError('int'), '$order->setCode(1.5);'];
        yield 'type union' => [self::argumentError('int|string'), '$order->setCode(1.5);'];
        yield 'variable et non littéral' => [self::argumentError('string'), '$order->setCode($code);'];
        yield 'stub d\'une autre méthode' => [self::returnError(), '$mock->method(\'count\')->willReturn(85);'];
        yield 'aucun stub sur la ligne' => [self::returnError(), '$order->total();'];
        yield 'willReturn sans argument' => [self::returnError(), '$mock->method(\'total\')->willReturn();'];
        yield 'willReturn en callable de première classe' => [self::returnError(), '$mock->method(\'total\')->willReturn(...);'];
        yield 'aucune erreur de type' => ['OK (1 test, 1 assertion)', '$order->setCode(85);'];
        yield 'code invalide' => [self::argumentError('string'), '$order->setCode(85'];
    }

    private function fixer(): LiteralTypePreFixer
    {
        return new LiteralTypePreFixer((new ParserFactory())->createForNewestSupportedVersion(), new CallArgumentLocator());
    }

    private static function argumentError(string $type): string
    {
        return sprintf(
            'TypeError: App\Order::setCode(): Argument #1 ($code) must be of type %s, int given, called in /app/tests/Dynamic/OrderDynamicTest.php on line %d',
            $type,
            self::LINE,
        );
    }

    private static function returnError(): string
    {
        return 'PHPUnit\Framework\MockObject\IncompatibleReturnValueException: Method total may not return value of type int, its declared return type is "string"'
            . "\n\n/app/tests/Dynamic/OrderDynamicTest.php:" . self::LINE;
    }

    private static function testCode(string $statement): string
    {
        return <<<PHP
            <?php

            final class OrderDynamicTest extends TestCase
            {
                public function testOrder(): void
                {
                    $statement
                }
            }
            PHP;
    }
}
