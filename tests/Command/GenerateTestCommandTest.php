<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Command;

use Mika\TestGeneratorBundle\Command\DatabaseResolverCommand;
use Mika\TestGeneratorBundle\Command\GenerateTestCommand;
use Mika\TestGeneratorBundle\Dto\ResolvedClass;
use Mika\TestGeneratorBundle\Dto\TestTargetPath;
use Mika\TestGeneratorBundle\Exception\PhpStanNotFoundException;
use Mika\TestGeneratorBundle\Llm\LlmClientFactory;
use Mika\TestGeneratorBundle\Manager\SpecManager;
use Mika\TestGeneratorBundle\Refactor\FqcnImportRefactorer;
use Mika\TestGeneratorBundle\Reflection\SutCallGraph;
use Mika\TestGeneratorBundle\Resolver\ClassResolver;
use Mika\TestGeneratorBundle\Resolver\SkillResolver;
use Mika\TestGeneratorBundle\Resolver\TestPathResolver;
use Mika\TestGeneratorBundle\Service\TestFinalizer;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Support\FixtureTestClass;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Support\GeneratorHarness;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Support\StubUnitPromptBuilder;
use Mika\TestGeneratorBundle\Util\TimeFormater;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(GenerateTestCommand::class)]
final class GenerateTestCommandTest extends TestCase
{
    private string $projectDir;
    private string $testFile;
    private Filesystem $filesystem;
    private MockObject&ClassResolver $classResolver;
    private MockObject&SpecManager $specManager;
    private ?GeneratorHarness $harness = null;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->projectDir = sys_get_temp_dir() . '/test_' . bin2hex(random_bytes(8));
        $this->testFile = $this->projectDir . '/tests/Unit/FooTest.php';
        $this->filesystem->mkdir($this->projectDir);
        $this->classResolver = $this->createMock(ClassResolver::class);
        $this->specManager = $this->createMock(SpecManager::class);
    }

    protected function tearDown(): void
    {
        $this->harness?->cleanup();
        $this->filesystem->remove($this->projectDir);
    }

    #[Test]
    public function testAbsenceOfPhpunitBinaryReturnsFailure(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['class' => 'AnyClass']));
        self::assertStringContainsString('PHPUnit n\'est pas installé', $tester->getDisplay());
    }

    #[Test]
    public function testAbsenceOfPhpunitConfigReturnsFailure(): void
    {
        $this->filesystem->dumpFile($this->projectDir . '/vendor/bin/phpunit', '');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['class' => 'AnyClass']));
        self::assertStringContainsString('Aucun fichier de configuration PHPUnit', $tester->getDisplay());
    }

    #[DataProvider('provideConfigFiles')]
    #[Test]
    public function testEachPhpunitConfigNameIsAccepted(string $config): void
    {
        $this->installPhpunit($config);
        $this->classResolver->method('resolve')->willThrowException(new \InvalidArgumentException('Étape suivante atteinte'));
        $tester = $this->tester();
        $tester->execute(['class' => 'AnyClass']);

        self::assertStringContainsString('Étape suivante atteinte', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideConfigFiles(): iterable
    {
        yield 'phpunit.xml' => ['phpunit.xml'];
        yield 'phpunit.xml.dist' => ['phpunit.xml.dist'];
        yield 'phpunit.dist.xml' => ['phpunit.dist.xml'];
    }

    #[Test]
    public function testIncompatibilityOfUnitAndFunctionalFlagsReturnsFailure(): void
    {
        $this->installPhpunit();
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['class' => 'AnyClass', '--unit' => true, '--functional' => true]));
        self::assertStringContainsString('à la fois --unit et --functional', $tester->getDisplay());
    }

    #[Test]
    public function testInvalidClassResolutionReturnsFailure(): void
    {
        $this->installPhpunit();
        $this->classResolver->method('resolve')->willThrowException(new \InvalidArgumentException('Classe introuvable'));
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['class' => 'Invalid']));
        self::assertStringContainsString('Classe introuvable', $tester->getDisplay());
    }

    #[Test]
    public function testNewTestIsWrittenWithoutQuestion(): void
    {
        // ÉTANT DONNÉ une classe sans test
        $this->resolvableClass();
        $tester = $this->tester([$this->greenCode()]);

        // QUAND on lance la commande
        $status = $tester->execute(['class' => 'Foo']);

        // ALORS le test est écrit dans son dossier, avec son vrai nom
        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertStringContainsString('namespace App\Tests\Unit;', $this->written());
        self::assertStringContainsString('class FooTest', $this->written());
        self::assertStringNotContainsString('Voulez-vous', $tester->getDisplay());
        self::assertStringNotContainsString('git restore', $tester->getDisplay());
    }

    #[Test]
    public function testRefusingMergeKeepsExistingTestAndNeverCallsLlm(): void
    {
        // ÉTANT DONNÉ un test existant
        $this->resolvableClass();
        $this->filesystem->dumpFile($this->testFile, '<?php // mon test');
        $this->specManager->expects(self::never())->method('resolveOrGenerateSpecContent');
        $tester = $this->tester();
        $tester->setInputs(['no']);

        // QUAND l'utilisateur refuse la fusion
        $status = $tester->execute(['class' => 'Foo']);

        // ALORS rien n'est modifié et le LLM n'est pas appelé
        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Génération annulée', $tester->getDisplay());
        self::assertSame('<?php // mon test', $this->written());
        self::assertSame(0, $this->harness?->client->callCount());
    }

    #[Test]
    public function testAcceptingMergeSendsExistingTestToLlm(): void
    {
        // ÉTANT DONNÉ un test existant
        $this->resolvableClass();
        $this->filesystem->dumpFile($this->testFile, "<?php\nnamespace App\\Tests\\Unit;\nclass FooTest { /* ancien */ }");
        $tester = $this->tester([$this->greenCode()]);
        $tester->setInputs(['yes']);

        // QUAND l'utilisateur accepte la fusion
        $status = $tester->execute(['class' => 'Foo']);

        // ALORS le test existant est transmis, et la commande explique comment revenir en arrière
        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertStringContainsString('/* ancien */', $this->harness?->client->conversations[0][1]['content'] ?? '');
        self::assertStringContainsString('testAlpha', $this->written());
        self::assertStringContainsString('git restore tests/Unit/FooTest.php', $tester->getDisplay());
    }

    #[Test]
    public function testRefusingToOverwriteUncommittedChangesReturnsFailure(): void
    {
        // ÉTANT DONNÉ un test existant jamais commité dans un dépôt Git
        $this->resolvableClass();
        $this->filesystem->dumpFile($this->testFile, '<?php // mon test');
        (new Process(['git', 'init', '--quiet'], $this->projectDir))->mustRun();
        $tester = $this->tester();
        $tester->setInputs(['yes', 'no']);

        // QUAND l'utilisateur accepte la fusion, mais pas l'écrasement
        $status = $tester->execute(['class' => 'Foo']);

        // ALORS la commande échoue sans rien modifier
        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('modifications non versionnées', $tester->getDisplay());
        self::assertSame('<?php // mon test', $this->written());
        self::assertSame(0, $this->harness?->client->callCount());
    }

    #[Test]
    public function testUnknownSpecPathStopsBeforeCallingLlm(): void
    {
        $this->resolvableClass();
        $this->specManager->method('resolveOrGenerateSpecContent')->willThrowException(new \InvalidArgumentException('Spec introuvable'));
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['class' => 'Foo', '--spec' => 'absent.md']));
        self::assertStringContainsString('Spec introuvable', $tester->getDisplay());
        self::assertSame(0, $this->harness?->client->callCount());
    }

    #[DataProvider('provideGenerationErrors')]
    #[Test]
    public function testGenerationErrorsAreExplained(\Throwable $error, string $expected): void
    {
        $this->resolvableClass();
        $tester = $this->tester([static fn (): string => throw $error]);

        self::assertSame(Command::FAILURE, $tester->execute(['class' => 'Foo']));
        // La console coupe les lignes longues (« \n !   ») : on les recolle avant de comparer
        self::assertStringContainsString($expected, (string) preg_replace('/\s*\n\s*!?\s*/', ' ', $tester->getDisplay()));
        self::assertFileDoesNotExist($this->testFile);
    }

    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function provideGenerationErrors(): iterable
    {
        yield 'PHPStan absent' => [PhpStanNotFoundException::create(), 'composer require --dev phpstan/phpstan'];
        yield 'JSON invalide' => [new \JsonException('Syntax error'), 'réponse JSON'];
        yield 'autre erreur' => [new \RuntimeException('Panne réseau'), 'Panne réseau'];
    }

    private function installPhpunit(string $config = 'phpunit.xml'): void
    {
        $this->filesystem->dumpFile($this->projectDir . '/vendor/bin/phpunit', '');
        $this->filesystem->dumpFile($this->projectDir . '/' . $config, '');
    }

    private function resolvableClass(): void
    {
        $this->installPhpunit();
        $file = $this->projectDir . '/src/Foo.php';
        $this->filesystem->dumpFile($file, FixtureTestClass::SUT_CODE);
        $this->classResolver->method('resolve')->willReturn(new ResolvedClass(className: 'App\Service\Foo', filePath: $file));
    }

    /**
     * @param list<string|callable> $responses réponses du faux LLM
     */
    private function tester(array $responses = []): CommandTester
    {
        $this->harness = new GeneratorHarness($responses, [new StubUnitPromptBuilder()]);
        $llmFactory = $this->createMock(LlmClientFactory::class);
        $llmFactory->method('getDefaultModel')->willReturn('scripted-model');
        $pathResolver = $this->createMock(TestPathResolver::class);
        $pathResolver->method('resolve')->willReturn(new TestTargetPath('App\Tests\Unit', \dirname($this->testFile), $this->testFile));

        return new CommandTester(new GenerateTestCommand(
            $this->harness->generator,
            $llmFactory,
            $this->projectDir,
            $this->classResolver,
            $pathResolver,
            $this->specManager,
            $this->createMock(DatabaseResolverCommand::class),
            new TestFinalizer(new FqcnImportRefactorer(), $this->harness->generator),
            new SutCallGraph((new ParserFactory())->createForNewestSupportedVersion()),
            new TimeFormater(),
            new SkillResolver(),
        ));
    }

    private function written(): string
    {
        return (string) file_get_contents($this->testFile);
    }

    private function greenCode(): string
    {
        return FixtureTestClass::build(FixtureTestClass::method('testAlpha'));
    }
}
