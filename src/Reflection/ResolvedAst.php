<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Reflection;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;

/**
 * Analyse un code source et remplace les noms courts par les noms de classes complets.
 */
final class ResolvedAst
{
    /**
     * @return array<Node>|null null si le code n'est pas analysable
     */
    public static function parse(Parser $parser, string $code): ?array
    {
        try {
            $stmts = $parser->parse($code) ?? [];
        } catch (Error) {
            return null;
        }
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());

        return $traverser->traverse($stmts);
    }
}
