<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Quality;

use PhpParser\Node;

final class TestMethodMark
{
    /**
     * La méthode est-elle déclarée comme test, par son préfixe `test` ou par l'attribut `#[Test]` (nom court ou complet) ?
     */
    public static function isOn(Node\Stmt\ClassMethod $method): bool
    {
        if (str_starts_with(strtolower($method->name->toString()), 'test')) {
            return true;
        }
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                if (1 === preg_match('/(?:^|\\\\)Test$/', $attr->name->toString())) {
                    return true;
                }
            }
        }

        return false;
    }
}
