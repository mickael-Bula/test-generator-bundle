<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor\Fixture;

use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\Mutable;

final class GreetingService
{
    public function __construct(private NameProvider $names)
    {
    }

    public function greet(string $prefix, string $suffix = ''): string
    {
        return $prefix . $this->names->name() . $suffix;
    }

    public function version(): int
    {
        return 1;
    }

    public function badge(string $text): Mutable
    {
        $badge = new Mutable();
        $badge->setLabel($text);

        return $badge;
    }
}
