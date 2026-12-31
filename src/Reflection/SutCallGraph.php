<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Reflection;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\Parser;

final readonly class SutCallGraph
{
    public function __construct(private Parser $parser) {}

    /**
     * @param \ReflectionClass<object> $sut
     *
     * @return list<string> méthodes publiques dont l'exécution atteint $target, directement ou par des méthodes non publiques
     */
    public function publicCallersOf(\ReflectionClass $sut, string $target): array
    {
        $calls = $this->internalCalls($sut);

        $reaches = static function (string $from) use ($calls, $sut, $target): bool {
            /** @var array<string, true> $seen */
            $seen = [];
            $stack = [$from];
            while ([] !== $stack) {
                foreach ($calls[array_pop($stack)] ?? [] as $callee) {
                    if (0 === strcasecmp($callee, $target)) {
                        return true;
                    }
                    if (!isset($seen[$callee]) && $sut->hasMethod($callee) && !$sut->getMethod($callee)->isPublic()) {
                        $seen[$callee] = true;
                        $stack[] = $callee;
                    }
                }
            }

            return false;
        };

        $callers = [];
        foreach ($sut->getMethods(\ReflectionMethod::IS_PUBLIC) as $public) {
            if (!$public->isConstructor() && $reaches($public->getName())) {
                $callers[] = $public->getName();
            }
        }

        return $callers;
    }

    /**
     * @param \ReflectionClass<object> $class
     *
     * @return array<string, list<string>> méthode => méthodes de $this qu'elle appelle directement
     */
    public function internalCalls(\ReflectionClass $class): array
    {
        $file = $class->getFileName();
        if (false === $file) {
            return [];
        }
        try {
            $stmts = $this->parser->parse((string) file_get_contents($file)) ?? [];
        } catch (Error) {
            return [];
        }

        $finder = new NodeFinder();
        $calls = [];
        foreach ($finder->findInstanceOf($stmts, Node\Stmt\ClassMethod::class) as $method) {
            $callees = [];
            foreach ($finder->findInstanceOf($method->stmts ?? [], Node\Expr\MethodCall::class) as $call) {
                if ($call->var instanceof Node\Expr\Variable && 'this' === $call->var->name && $call->name instanceof Node\Identifier) {
                    $callees[] = $call->name->toString();
                }
            }
            $calls[$method->name->toString()] = array_values(array_unique($callees));
        }

        return $calls;
    }
}
