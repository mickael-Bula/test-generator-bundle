<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Interceptor\Support;

use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * « actually called 0 times » alors que le test déclare `expects()` APRÈS l'appel du SUT : on le remonte avant le QUAND.
 *
 * @noinspection PhpUnused
 */
#[AsTaggedItem(priority: 45)]
final readonly class LateExpectationPreFixer implements TestPreFixerInterface
{
    public function __construct(private MockCountAnalyzer $analyzer) {}

    /**
     * @throws \ReflectionException
     */
    public function fix(string $errorOutput, string $testCode): ?string
    {
        $moves = [];
        foreach ($this->analyzer->analyze($errorOutput, $testCode) as $f) {
            if ('wrong-count' === $f->kind && 0 === $f->observed && null !== $f->expectation && null !== $f->moveBefore) {
                $moves[] = [$f->expectation, $f->moveBefore];
            }
        }

        return ExpectationMover::move($testCode, $moves);
    }
}
