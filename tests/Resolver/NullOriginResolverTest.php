<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Resolver;

use Mika\TestGeneratorBundle\Resolver\NullOriginResolver;
use Mika\TestGeneratorBundle\Tests\Resolver\Fixture\Candle;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(NullOriginResolver::class)]
final class NullOriginResolverTest extends TestCase
{
    private const CLOSE = ['class' => Candle::class, 'getter' => 'getClose', 'returnType' => '?float', 'ctorParam' => '?float $close = NULL'];
    private const LABEL = ['class' => Candle::class, 'getter' => 'getLabel', 'returnType' => '?string', 'ctorParam' => null];

    /**
     * @param list<array{class: string, getter: string, returnType: string, ctorParam: ?string}> $expected
     */
    #[DataProvider('provideExpressions')]
    #[Test]
    public function testRetrouveLesGettersQuiPeuventRenvoyerNull(string $expression, array $expected): void
    {
        // ÉTANT DONNÉ l'expression passée en argument, et des classes voisines dont une seule a ces getters
        $statement = ((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $expression . ';') ?? [])[0] ?? null;
        self::assertInstanceOf(Expression::class, $statement);

        // QUAND on cherche l'origine du null
        $origins = (new NullOriginResolver())->resolve($statement->expr, ['App\Unknown', \stdClass::class, Candle::class]);

        // ALORS seuls les getters nullables sont cités
        self::assertSame($expected, $origins);
    }

    /**
     * @return iterable<string, array{string, list<array{class: string, getter: string, returnType: string, ctorParam: ?string}>}>
     */
    public static function provideExpressions(): iterable
    {
        yield 'getter alimenté par le constructeur' => ['$candle->getClose()', [self::CLOSE]];
        yield 'getter sans paramètre de constructeur' => ['$candle->getLabel()', [self::LABEL]];
        yield 'appel nullsafe' => ['$candle?->getClose()', [self::CLOSE]];
        yield 'appel chaîné' => ['$this->repository->find(1)->getClose()', [self::CLOSE]];
        yield 'imbriqué dans un autre appel' => ['round($candle->getClose())', [self::CLOSE]];
        yield 'plusieurs getters, dans l\'ordre' => ['$a->getLabel() . $b->getClose()', [self::LABEL, self::CLOSE]];
        yield 'getter jamais null' => ['$candle->getOpen()', []];
        yield 'getter sans type de retour' => ['$candle->getUntyped()', []];
        yield 'nom de méthode dynamique' => ['$candle->{$getter}()', []];
        yield 'appel statique' => ['Candle::getClose()', []];
        yield 'variable simple' => ['$candle', []];
    }
}
