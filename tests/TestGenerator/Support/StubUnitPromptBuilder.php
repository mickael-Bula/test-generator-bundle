<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\TestGenerator\Support;

use Mika\TestGeneratorBundle\PromptBuilder\TestPromptBuilderInterface;

/** Constructeur de prompt « unit » minimal : le prompt contient le test existant, pour vérifier qu'il est transmis. */
final class StubUnitPromptBuilder implements TestPromptBuilderInterface
{
    public function supports(string $type): bool
    {
        return 'unit' === $type;
    }

    public function buildPrompt(
        string $classCode,
        string $filePath,
        string $fqcn,
        string $className,
        ?string $methodName = null,
        ?string $existingTestCode = null,
        ?string $specContent = null,
        ?string $provider = null,
    ): array {
        return ['system' => 'PROMPT UNITAIRE', 'user' => "SPEC : $specContent\nTEST EXISTANT : $existingTestCode"];
    }
}
