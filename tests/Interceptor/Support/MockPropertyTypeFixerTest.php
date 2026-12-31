<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor\Support;

use Mika\TestGeneratorBundle\Interceptor\Support\MockPropertyTypeFixer;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\FinalDependency;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\Mutable;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(MockPropertyTypeFixer::class)]
final class MockPropertyTypeFixerTest extends TestCase
{
    /** Ligne de l'instruction placée par testCode(). */
    private const LINE = 10;

    private const CALL = '$this->dependency->expects(self::once());';

    #[DataProvider('provideFixableTypes')]
    #[Test]
    public function testLeTypeDeLaProprieteAccepteUnMock(string $class, string $type, string $expected): void
    {
        // ÉTANT DONNÉ une propriété typée par la seule classe doublée, que PHPStan refuse de traiter en mock
        $code = self::testCode($type, self::CALL);

        // QUAND le correcteur s'applique
        $fixed = $this->fixer()->fix(self::report($class), $code);

        // ALORS seul le type de cette propriété change
        self::assertSame(self::testCode($expected, self::CALL), $fixed);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideFixableTypes(): iterable
    {
        $intersection = '\\' . Mutable::class . '&\\' . MockObject::class;

        yield 'classe' => [Mutable::class, '\\' . Mutable::class, $intersection];
        yield 'classe nullable' => [Mutable::class, '?\\' . Mutable::class, $intersection];
        yield 'classe finale : union, car l\'intersection serait impossible' => [
            FinalDependency::class,
            '\\' . FinalDependency::class,
            '\\' . MockObject::class . '|\\' . FinalDependency::class,
        ];
    }

    #[DataProvider('provideUnfixableCases')]
    #[Test]
    public function testNeToucheARienHorsDeCeCas(string $report, string $type, string $statement = self::CALL): void
    {
        self::assertNull($this->fixer()->fix($report, self::testCode($type, $statement)));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     */
    public static function provideUnfixableCases(): iterable
    {
        $type = '\\' . Mutable::class;
        $report = self::report(Mutable::class);

        yield 'déjà une intersection' => [$report, $type . '&\\' . MockObject::class];
        yield 'propriété non typée' => [$report, ''];
        yield 'autre type' => [$report, '\\' . FinalDependency::class];
        yield 'propriété non déclarée' => [$report, $type, '$this->unknown->expects(self::once());'];
        yield 'variable locale' => [$report, $type, '$dependency->expects(self::once());'];
        yield 'nom de propriété dynamique' => [$report, $type, '$this->{$name}->expects(self::once());'];
        yield 'autre ligne' => [self::report(Mutable::class, self::LINE + 1), $type];
        yield 'aucune erreur' => ['[OK] No errors', $type];
        yield 'code invalide' => [$report, $type, '$this->dependency->expects('];
    }

    private function fixer(): MockPropertyTypeFixer
    {
        return new MockPropertyTypeFixer((new ParserFactory())->createForNewestSupportedVersion());
    }

    private static function report(string $class, int $line = self::LINE): string
    {
        return sprintf('- Ligne %d : Call to an undefined method %s::expects().', $line, $class);
    }

    private static function testCode(string $type, string $statement): string
    {
        return <<<PHP
            <?php

            final class ServiceDynamicTest extends TestCase
            {
                private $type \$dependency;
                private \App\Other \$other;

                protected function setUp(): void
                {
                    $statement
                }
            }
            PHP;
    }
}
