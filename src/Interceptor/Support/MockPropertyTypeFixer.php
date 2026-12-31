<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Interceptor\Support;

use Mika\TestGeneratorBundle\Reflection\ResolvedAst;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** @noinspection PhpUnused */
#[AsTaggedItem(priority: 0)]
final readonly class MockPropertyTypeFixer implements TestPreFixerInterface
{
    private const MOCK_OBJECT = 'PHPUnit\Framework\MockObject\MockObject';
    private const PATTERN = '/(?:Ligne|Line)\s+(?<line>\d+)\s*:\s*Call to an undefined method (?<class>[\w\\\\]+)::(?<method>expects|method)\(\)/';

    public function __construct(private Parser $parser) {}

    /** @return string|null le test corrigé, ou null si rien n'a pu être corrigé */
    public function fix(string $errorOutput, string $testCode): ?string
    {
        preg_match_all(self::PATTERN, $errorOutput, $errors, PREG_SET_ORDER);
        if ([] === $errors) {
            return null;
        }

        $stmts = ResolvedAst::parse($this->parser, $testCode);
        if (null === $stmts) {
            return null;
        }

        $finder = new NodeFinder();
        $edits = []; // position de début => [position de fin, remplacement]

        foreach ($errors as $e) {
            $line = (int) $e['line'];
            if (method_exists($e['class'], $e['method'])) {
                continue; // la méthode existe vraiment : ce n'est pas un problème de type de mock
            }

            // PHPStan rapporte la ligne de l'appel ; selon les versions, début de l'expression ou nom de la méthode
            $call = $finder->findFirst($stmts, static fn (Node $n): bool => $n instanceof Node\Expr\MethodCall
                && $n->name instanceof Node\Identifier
                && $n->name->toString() === $e['method']
                && ($n->name->getStartLine() === $line || $n->getStartLine() === $line)
                && $n->var instanceof Node\Expr\PropertyFetch
                && $n->var->var instanceof Node\Expr\Variable
                && 'this' === $n->var->var->name
                && $n->var->name instanceof Node\Identifier);
            if (!$call instanceof Node\Expr\MethodCall
                || !$call->var instanceof Node\Expr\PropertyFetch
                || !$call->var->name instanceof Node\Identifier) {
                continue;
            }

            $propName = $call->var->name->toString();
            $property = $finder->findFirst($stmts, static fn (Node $n): bool => $n instanceof Node\Stmt\Property
                && [] !== array_filter($n->props, static fn ($p): bool => $p->name->toString() === $propName));

            $type = $property instanceof Node\Stmt\Property ? $property->type : null;
            $inner = $type instanceof Node\NullableType ? $type->type : $type; // `?X` devient `X&MockObject`
            if (null === $type || !$inner instanceof Node\Name || $inner->toString() !== $e['class']) {
                continue; // type déjà intersection/union, ou propriété non typée : on laisse au LLM
            }

            $final = class_exists($e['class']) && (new \ReflectionClass($e['class']))->isFinal();

            $edits[$type->getStartFilePos()] = [
                $type->getEndFilePos(),
                // Classe `final` : l'intersection serait `never`. On déclare donc une union à la place de l'intersection.
                $final ? '\\' . self::MOCK_OBJECT . '|\\' . $e['class'] : '\\' . $e['class'] . '&\\' . self::MOCK_OBJECT,
            ];
        }

        return SourceEdits::replace($testCode, $edits);
    }
}
