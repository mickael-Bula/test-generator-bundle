<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Reflection\Fixture;

/** Appels internes variés : relais privé, cycle, relais public, autre objet, appel dynamique. */
final class OrderWorkflow
{
    public function __construct(private ?self $other = null)
    {
        $this->validate();
    }

    public function submit(): void
    {
        $this->validate();
        $this->save();
    }

    public function cancel(): void
    {
        $this->save();
    }

    public function retry(): void
    {
        $this->submit();
    }

    public function call(string $method): void
    {
        $this->{$method}();
    }

    private function validate(): void
    {
        $this->check();
    }

    private function check(): void
    {
        if (null !== $this->other) {
            $this->validate();
        }
    }

    private function save(): void
    {
        $this->other?->check();
        $copy = clone $this;
        $copy->check();
    }
}
