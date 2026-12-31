<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Reflection;

use Mika\TestGeneratorBundle\Reflection\SutCallGraph;
use Mika\TestGeneratorBundle\Tests\Reflection\Fixture\OrderWorkflow;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SutCallGraph::class)]
final class SutCallGraphTest extends TestCase
{
    /**
     * @param class-string $sut
     * @param list<string> $expected
     */
    #[DataProvider('provideTargets')]
    #[Test]
    public function testDonneLesMethodesPubliquesQuiAtteignentLaCible(string $sut, string $target, array $expected): void
    {
        $graph = new SutCallGraph((new ParserFactory())->createForNewestSupportedVersion());

        self::assertSame($expected, $graph->publicCallersOf(new \ReflectionClass($sut), $target));
    }

    /**
     * @return iterable<string, array{class-string, string, list<string>}>
     */
    public static function provideTargets(): iterable
    {
        yield 'appel direct depuis deux méthodes' => [OrderWorkflow::class, 'save', ['submit', 'cancel']];
        yield 'constructeur jamais proposé' => [OrderWorkflow::class, 'validate', ['submit']];
        yield 'relais privé, malgré un cycle et l\'appel sur un autre objet' => [OrderWorkflow::class, 'check', ['submit']];
        yield 'casse différente' => [OrderWorkflow::class, 'SAVE', ['submit', 'cancel']];
        yield 'cible publique' => [OrderWorkflow::class, 'submit', ['retry']];
        yield 'cible jamais appelée' => [OrderWorkflow::class, 'unknown', []];
        yield 'classe interne de PHP, sans source' => [\ArrayObject::class, 'count', []];
    }
}
