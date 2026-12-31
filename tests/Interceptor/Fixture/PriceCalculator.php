<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor\Fixture;

final class PriceCalculator
{
    public function total(float $price, int $quantity): float
    {
        return $price * $quantity;
    }

    public function isFree(float $price): bool
    {
        return 0.0 === $price;
    }

    /** @return array{gross: float, label: string} */
    public function summary(float $price): array
    {
        $gross = $this->addTax($price);

        return [
            'gross' => $gross,
            'label' => $this->describe($price),
        ];
    }

    private function addTax(float $price): float
    {
        return $price * 1.2;
    }

    private function describe(float $price): string
    {
        return 'Prix : ' . $price;
    }
}
