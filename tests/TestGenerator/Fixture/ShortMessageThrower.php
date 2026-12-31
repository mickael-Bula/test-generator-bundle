<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture;

/** Message dont la partie fixe est trop courte pour identifier l'erreur à elle seule. */
final class ShortMessageThrower
{
    public function run(int $id): void
    {
        throw new \LogicException(sprintf('Code %d', $id));
    }
}
