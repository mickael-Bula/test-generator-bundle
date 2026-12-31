<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Resolver\Fixture;

final class Candle
{
    private ?string $label = null;

    public function __construct(private float $open, private ?float $close = null)
    {
    }

    public function getOpen(): float
    {
        return $this->open;
    }

    public function getClose(): ?float
    {
        return $this->close;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    /** @return mixed */
    public function getUntyped()
    {
        return $this->label;
    }
}
