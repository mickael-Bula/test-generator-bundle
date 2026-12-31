<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Service;

use Mika\TestGeneratorBundle\Exception\TestCorrectionException;
use Mika\TestGeneratorBundle\PromptBuilder\FunctionalTestPromptBuilder;
use Mika\TestGeneratorBundle\Service\TestGenerator;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Support\FixtureTestClass;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Support\GeneratorHarness;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Support\ScriptedLlmClient;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Support\StubUnitPromptBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TestGenerator::class)]
final class TestGeneratorTest extends TestCase
{
    private ?GeneratorHarness $harness = null;

    protected function tearDown(): void
    {
        $this->harness?->cleanup();
        $this->harness = null;
    }

    #[Test]
    public function testReturnsBuilderWhenTypeIsSupported(): void
    {
        // ÉTANT DONNÉ un LLM qui renvoie un test vert
        $h = $this->harness([$this->greenCode()]);

        // QUAND on génère un test unitaire
        $this->generate($h, 'unit');

        // ALORS le prompt vient du constructeur « unit »
        self::assertSame('PROMPT UNITAIRE', $h->client->conversations[0][0]['content']);
    }

    #[Test]
    public function testFunctionalTypeUsesFunctionalBuilder(): void
    {
        // ÉTANT DONNÉ un LLM qui renvoie un test vert
        $h = $this->harness([$this->greenCode()]);

        // QUAND on génère un test fonctionnel
        $code = $this->generate($h, 'functional');

        // ALORS le prompt demande un WebTestCase, et le code est livré
        self::assertStringContainsString('WebTestCase', $h->client->conversations[0][0]['content']);
        self::assertStringContainsString('testAlpha', $code);
    }

    #[Test]
    public function testThrowsExceptionWhenNoBuilderSupportsType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Aucun prompt builder trouvé pour le type "unknown".');

        $this->generate($this->harness([]), 'unknown');
    }

    #[Test]
    public function testGenerateForClassThrowsExceptionAndSavesFailedTestOnMaxAttempts(): void
    {
        // ÉTANT DONNÉ un LLM dont le code provoque toujours une erreur fatale
        $fatal = FixtureTestClass::build(FixtureTestClass::fatalMethod('testAlpha'));
        $h = $this->harness([$fatal, $fatal, $fatal]);

        // QUAND on génère
        try {
            $this->generate($h, 'unit');
            self::fail('Une TestCorrectionException était attendue.');
        } catch (TestCorrectionException $e) {
            // ALORS l'échec indique où le test est conservé
            self::assertStringContainsString('Impossible de générer un test valide (PHPUnit) pour Foo.', $e->getMessage());
            self::assertStringContainsString('Sauvegardé dans : ' . $h->dir . '/failed_tests/', $e->getMessage());
        }

        // ET trois tentatives ont eu lieu
        self::assertSame(3, $h->client->callCount());
        self::assertCount(3, $h->runner->runs);

        // ET le test et son rapport sont écrits
        $files = glob($h->dir . '/failed_tests/*_Foo_FailedTest.php') ?: [];
        self::assertCount(1, $files);
        self::assertStringEqualsFile($files[0], $fatal);
        self::assertStringContainsString('PHP Fatal error', (string) file_get_contents(substr($files[0], 0, -4) . '.log'));
    }

    #[Test]
    public function testReplaceDynamicHeadersInExistingTestCode(): void
    {
        $result = $this->harness([])->generator->replaceDynamicHeadersInExistingTestCode(
            'namespace App\Tests; class FooTest {}',
            'App\Tests',
            'Foo',
        );

        self::assertSame('namespace App\Tests\Dynamic; class FooDynamicTest {}', $result);
    }

    /**
     * @param list<string> $responses
     */
    private function harness(array $responses): GeneratorHarness
    {
        return $this->harness = new GeneratorHarness($responses, [new StubUnitPromptBuilder(), new FunctionalTestPromptBuilder()]);
    }

    private function generate(GeneratorHarness $h, string $type): string
    {
        return $h->generator->generateForClass(
            FixtureTestClass::SUT_CODE,
            'src/Service/Foo.php',
            'App\Service\Foo',
            'Foo',
            type: $type,
            provider: ScriptedLlmClient::PROVIDER,
        );
    }

    private function greenCode(): string
    {
        return FixtureTestClass::build(FixtureTestClass::method('testAlpha'));
    }
}
