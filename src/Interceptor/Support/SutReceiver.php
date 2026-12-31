<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Interceptor\Support;

use PhpParser\Node;
use PhpParser\NodeFinder;

/**
 * Reconnaît la classe testée (SUT) dans un test : la propriété `$this->sut`, ou une variable locale créée avec `new SUT`.
 */
final readonly class SutReceiver
{
    /**
     * @param array<string, true> $variables
     */
    private function __construct(private ?string $property, private array $variables)
    {
    }

    /**
     * @param array<Node> $body     corps du test, déjà passé par NameResolver
     * @param string|null $sutClass FQCN sans antislash initial, ou null si la classe testée est inconnue
     */
    public static function in(array $body, ?string $sutClass, ?string $property): self
    {
        $variables = [];
        foreach ((new NodeFinder())->findInstanceOf($body, Node\Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Node\Expr\Variable && \is_string($assign->var->name)
                && $assign->expr instanceof Node\Expr\New_ && $assign->expr->class instanceof Node\Name
                && $assign->expr->class->toString() === $sutClass) {
                $variables[$assign->var->name] = true;
            }
        }

        return new self($property, $variables);
    }

    public function is(Node\Expr $receiver): bool
    {
        if ($receiver instanceof Node\Expr\Variable) {
            return \is_string($receiver->name) && isset($this->variables[$receiver->name]);
        }

        return null !== $this->property
            && $receiver instanceof Node\Expr\PropertyFetch
            && $receiver->var instanceof Node\Expr\Variable && 'this' === $receiver->var->name
            && $receiver->name instanceof Node\Identifier && $receiver->name->toString() === $this->property;
    }
}
