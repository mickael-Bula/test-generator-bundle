<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor\Support;

use Mika\TestGeneratorBundle\Interceptor\Support\CallArgumentLocator;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CallArgumentLocator::class)]
final class CallArgumentLocatorTest extends TestCase
{
    #[DataProvider('provideLocatedArguments')]
    #[Test]
    public function testRetrouveLExpressionPassee(string $code, string $method, int $line, int $position, string $param, string $expected): void
    {
        $argument = (new CallArgumentLocator())->find($this->parse($code), 'App\Order', $method, $line, $position, $param);

        self::assertNotNull($argument);
        self::assertSame($expected, (new Standard())->prettyPrintExpr($argument));
    }

    /**
     * @return iterable<string, array{string, string, int, int, string, string}>
     */
    public static function provideLocatedArguments(): iterable
    {
        yield 'par position' => ['$order->add(1, 2);', 'add', 1, 2, 'quantity', '2'];
        yield 'par nom, ordre inversé' => ['$order->add(quantity: 2, id: 1);', 'add', 1, 1, 'id', '1'];
        yield 'appel statique' => ['\App\Order::add(1);', 'add', 1, 1, 'id', '1'];
        yield 'casse du nom de méthode' => ['$order->ADD(1);', 'add', 1, 1, 'id', '1'];
        yield 'constructeur importé' => ['use App\Order; new Order(7);', '__construct', 1, 1, 'id', '7'];
        yield 'appel sur plusieurs lignes' => ["\$order->add(\n    1,\n    2,\n);", 'add', 3, 2, 'quantity', '2'];
        yield 'appels chaînés, celui de la ligne' => ["\$order\n    ->add(1)\n    ->add(2);", 'add', 3, 1, 'id', '2'];
    }

    #[DataProvider('provideUnlocatedArguments')]
    #[Test]
    public function testRenvoieNullPlutotQueDeDeviner(string $code, string $method = 'add', int $line = 1): void
    {
        self::assertNull((new CallArgumentLocator())->find($this->parse($code), 'App\Order', $method, $line, 1, 'id'));
    }

    /**
     * @return iterable<string, array{0: string, 1?: string, 2?: int}>
     */
    public static function provideUnlocatedArguments(): iterable
    {
        yield 'arguments dépliés' => ['$order->add(...$arguments);'];
        yield 'callable de première classe' => ['$order->add(...);'];
        yield 'aucun argument' => ['$order->add();'];
        yield 'autre méthode' => ['$order->remove(1);'];
        yield 'autre classe construite' => ['new \App\Invoice(1);', '__construct'];
        yield 'classe anonyme' => ['new class(1) {};', '__construct'];
        yield 'autre ligne' => ['$order->add(1);', 'add', 2];
        yield 'deux appels sur la même ligne' => ['$order->add(1); $order->add(2);'];
    }

    /**
     * @return array<Node>
     */
    private function parse(string $code): array
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());

        return $traverser->traverse((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $code) ?? []);
    }
}
