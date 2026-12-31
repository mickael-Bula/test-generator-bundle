<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\DependencyInjection;

use Mika\TestGeneratorBundle\DependencyInjection\TestGeneratorExtension;
use Mika\TestGeneratorBundle\Functional\Generation\FunctionalTestGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Charge la vraie configuration du bundle : une classe mal placée ou une exclusion erronée
 * empêche toutes les commandes de démarrer, sans qu'aucun test unitaire ne le voie.
 */
#[CoversClass(TestGeneratorExtension::class)]
final class ServicesConfigurationTest extends TestCase
{
    private const FUNCTIONAL = 'Mika\TestGeneratorBundle\Functional\\';

    #[Test]
    public function laConfigurationDesServicesSeCharge(): void
    {
        self::assertContains(FunctionalTestGenerator::class, $this->serviceIds());
    }

    #[Test]
    public function lesClassesFonctionnellesSansRoleDeServiceSontExclues(): void
    {
        $excluded = [
            self::FUNCTIONAL . 'Dto\\',
            self::FUNCTIONAL . 'Enum\\',
            self::FUNCTIONAL . 'Exception\\',
            self::FUNCTIONAL . 'Runtime\\',
            self::FUNCTIONAL . 'Support\\',
            self::FUNCTIONAL . 'Render\RenderOptions',
            self::FUNCTIONAL . 'Choice\LlmStepChooser',
        ];

        $unexpected = array_filter(
            $this->serviceIds(),
            static fn (string $id): bool => [] !== array_filter(
                $excluded,
                static fn (string $prefix): bool => str_starts_with($id, $prefix),
            ),
        );

        self::assertSame([], array_values($unexpected));
    }

    /**
     * @return list<string> identifiants des services réellement déclarés (hors classes exclues)
     */
    private function serviceIds(): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', \dirname(__DIR__, 2));
        (new TestGeneratorExtension())->load([], $container);

        return array_keys(array_filter(
            $container->getDefinitions(),
            static fn ($definition): bool => !$definition->hasTag('container.excluded'),
        ));
    }
}
