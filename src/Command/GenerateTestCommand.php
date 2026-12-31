<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Command;

use Mika\TestGeneratorBundle\Dto\GenerationResult;
use Mika\TestGeneratorBundle\Enum\TestType;
use Mika\TestGeneratorBundle\Exception\PhpStanNotFoundException;
use Mika\TestGeneratorBundle\Llm\LlmClientFactory;
use Mika\TestGeneratorBundle\Manager\SpecManager;
use Mika\TestGeneratorBundle\Reflection\SutCallGraph;
use Mika\TestGeneratorBundle\Resolver\ClassResolver;
use Mika\TestGeneratorBundle\Resolver\SkillResolver;
use Mika\TestGeneratorBundle\Resolver\TestPathResolver;
use Mika\TestGeneratorBundle\Service\TestFinalizer;
use Mika\TestGeneratorBundle\Service\TestGenerator;
use Mika\TestGeneratorBundle\Util\TimeFormater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

#[AsCommand(
    name: 'llm:generate:test',
    description: 'Génération de tests PHPUnit pour une classe donnée via le LLM configuré, avec validation automatique.',
)]
class GenerateTestCommand extends Command
{
    private const PHPUNIT_CONFIG_FILES = ['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml'];

    private SymfonyStyle $io;
    private string $normalizedProjectDir;

    public function __construct(
        private readonly TestGenerator $testGenerator,
        private readonly LlmClientFactory $llmFactory,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        private readonly ClassResolver $classResolver,
        private readonly TestPathResolver $pathResolver,
        private readonly SpecManager $specManager,
        private readonly DatabaseResolverCommand $databaseResolverCommand,
        private readonly TestFinalizer $finalizer,
        private readonly SutCallGraph $callGraph,
        private readonly TimeFormater $timeFormater,
        private readonly SkillResolver $skillResolver,
    )
    {
        parent::__construct();

        $this->normalizedProjectDir = rtrim(str_replace('\\', '/', $this->projectDir), '/');
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'class',
                InputArgument::REQUIRED,
                'Le nom de la classe à tester, ou son chemin, ou son namespace.'
            )
            ->addOption(
                'method',
                'm',
                InputOption::VALUE_REQUIRED,
                'Cibler une méthode spécifique de la classe à tester'
            )
            ->addOption(
                'model',
                null,
                InputOption::VALUE_OPTIONAL,
                'Modèle LLM spécifique à utiliser',
            )
            ->addOption(
                'spec',
                's',
                InputOption::VALUE_REQUIRED,
                'Chemin vers un fichier de spécification (.md) spécifique.'
            )
            ->addOption(
                'unit',
                'u',
                InputOption::VALUE_NONE,
                'Générer un test unitaire (par défaut)'
            )
            ->addOption(
                'functional',
                'f',
                InputOption::VALUE_NONE,
                'Générer un test fonctionnel'
            )
            ->addOption(
                'strict',
                null,
                InputOption::VALUE_NONE,
                'Ne retire aucun test irréparable : la génération échoue si un test reste en échec',
            );
    }

    /**
     * @throws ExceptionInterface
     * @throws \Exception
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $timezone = new \DateTimeZone('Europe/Paris');
        $startTime = new \DateTimeImmutable('now', $timezone);
        $startMicrotime = microtime(true);

        $this->io = new SymfonyStyle($input, $output);
        $this->io->text(sprintf('Début d\'exécution : <info>%s</info>', $startTime->format('H:i:s')));

        $targetInput = $input->getArgument('class');

        // 1. Vérifications de base (PHPUnit & Config)
        $phpunitBinary = $this->projectDir . '/vendor/bin/phpunit';
        if (!file_exists($phpunitBinary) && !file_exists($phpunitBinary . '.bat')) {
            $this->io->error('PHPUnit n\'est pas installé sur le projet hôte.');
            $this->io->note('Exécutez : composer require --dev phpunit/phpunit');

            return Command::FAILURE;
        }

        $hasConfig = array_filter(self::PHPUNIT_CONFIG_FILES, fn (string $file): bool => file_exists($this->projectDir . '/' . $file));
        if ([] === $hasConfig) {
            $this->io->error(sprintf(
                'Aucun fichier de configuration PHPUnit (%s) n\'a été trouvé à la racine du projet.',
                implode(', ', self::PHPUNIT_CONFIG_FILES),
            ));

            return Command::FAILURE;
        }

        try {
            $isUnit = (bool)$input->getOption('unit');
            $isFunctional = (bool)$input->getOption('functional');

            if ($isUnit && $isFunctional) {
                $this->io->error('Vous ne pouvez pas spécifier à la fois --unit et --functional.');
                return Command::FAILURE;
            }

            $testType = $isFunctional ? TestType::FUNCTIONAL : TestType::UNIT;

            if ($testType === TestType::FUNCTIONAL) {
                $this->io->section('Vérification de la base de données de test');
                $dbInput = new ArrayInput([]);
                if ($this->databaseResolverCommand->run($dbInput, $output) !== Command::SUCCESS) {
                    $this->io->error('La configuration de l\'environnement de test fonctionnel a échoué.');
                    return Command::FAILURE;
                }
            }

            $resolved = $this->classResolver->resolve($targetInput);
            $fqcn = $resolved->className;
            $filePath = $resolved->filePath;

            if (!file_exists($filePath)) {
                $this->io->error(sprintf('Le fichier "%s" n\'existe pas.', $filePath));
                return Command::FAILURE;
            }

            $classCode = file_get_contents($filePath);
            $this->io->note(sprintf('Classe ciblée : %s (%s)', $fqcn, $filePath));

            $skillsBytes = \strlen($this->skillResolver->resolveForClass($fqcn, $classCode));
            $this->io->text(sprintf('Skills injectés au prompt : <info>%d octets</info>', $skillsBytes));

            // Vérifie la visibilité de la méthode testée.
            $methodOption = $input->getOption('method');
            if (null !== $methodOption) {
                $reflection = new \ReflectionClass($fqcn);
                if ($reflection->hasMethod($methodOption) && !$reflection->getMethod($methodOption)->isPublic()) {
                    $callers = $this->callGraph->publicCallersOf($reflection, $methodOption);
                    $this->io->error(sprintf('« %s() » n\'est pas publique : elle ne se teste qu\'à travers les méthodes publiques qui l\'appellent.', $methodOption));
                    $this->io->note([] !== $callers
                        ? 'Méthodes publiques qui l\'atteignent : ' . implode(', ', $callers) . ' (relancez avec --method=<l\'une d\'elles>)'
                        : 'Aucune méthode publique ne l\'atteint.');

                    return Command::FAILURE;
                }
            }

            // Test existant : la question est posée avant tout appel au LLM
            $shortClassName = basename(str_replace('\\', '/', $fqcn));
            $testTargetPath = $this->pathResolver->resolve($fqcn, $shortClassName, $testType);
            $testFileExisted = file_exists($testTargetPath->filePath);
            if ($testFileExisted) {
                if (null === $methodOption && !$this->confirmMerge($testTargetPath->filePath)) {
                    $this->io->note('Génération annulée pour préserver vos tests existants.');

                    return Command::SUCCESS;
                }
                if (!$this->confirmUncommittedChanges($testTargetPath->filePath)) {
                    return Command::FAILURE;
                }
            }
        } catch (\InvalidArgumentException|\RuntimeException|\ReflectionException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }

        $model = $input->getOption('model') ?? $this->llmFactory->getDefaultModel();
        $provider = $this->llmFactory->getDefaultProvider();
        $customSpecPath = $input->getOption('spec');

        // Chargement ou génération de la spec métier
        try {
            $specContent = $this->specManager->resolveOrGenerateSpecContent(
                shortClassName: $shortClassName,
                classCode: $classCode,
                fqcn: $fqcn,
                methodName: $input->getOption('method'),
                testType: $testType->value,
                model: $model,
                provider: $provider,
                customPath: $customSpecPath
            );

            if ($specContent) {
                $this->io->info('Une spécification métier a été injectée dans le contexte du LLM.');
            }
        } catch (\InvalidArgumentException $e) {
            // Chemin --spec introuvable : l'erreur vient de la saisie, on n'appelle pas le LLM
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        } catch (\Throwable $e) {
            $this->io->warning(sprintf('Poursuite sans spec : %s', $e->getMessage()));
            $specContent = null;
        }

        $methodName = $input->getOption('method');

        $this->io->title(sprintf('Analyse (Extraction ciblée + Réflexion) et test %s pour : %s', $testType->label(), $shortClassName));

        try {
            if (
                !is_dir($testTargetPath->targetDirectory)
                && !mkdir($testTargetPath->targetDirectory, 0777, true)
                && !is_dir($testTargetPath->targetDirectory)
            ) {
                throw new \RuntimeException(sprintf('Le dossier "%s" n\'a pas été créé', $testTargetPath->targetDirectory));
            }

            $existingTestCode = null;
            if ($testFileExisted) {
                $this->io->note('Un fichier de test existant a été détecté pour fusion.');
                $existingTestCode = file_get_contents($testTargetPath->filePath);
                $existingTestCode = $this->testGenerator->replaceDynamicHeadersInExistingTestCode(
                    existingTestCode: $existingTestCode,
                    targetNamespace: $testTargetPath->targetNamespace,
                    className: $shortClassName,
                );
            }

            $strict = (bool) $input->getOption('strict');

            $this->io->comment(sprintf('Envoi du code au LLM (%s)...', $model));

            $result = $this->testGenerator->generate(
                classCode: $classCode,
                filePath: $filePath,
                fqcn: $fqcn,
                className: $shortClassName,
                model: $model,
                methodName: $methodName,
                existingTestCode: $existingTestCode,
                specContent: $specContent,
                type: $testType->value,
                provider: $provider,
                allowPartial: !$strict,
                onProgress: fn (string $message) => $this->io->writeln('  ' . $message),
            );
            $testCode = $result->code;

            // $testCode est encore au format App\Tests\Dynamic : c'est celui que le runner sait exécuter
            $final = $this->finalizer->finalize($testCode, $shortClassName);
            if (null !== $final['reason']) {
                $this->io->warning($final['reason']);
            }

            // On remplace les namespaces pour pointer vers le dossier de tests
            $cleanTestCode = $this->testGenerator->replaceDynamicHeadersInTestCode(
                testCode: $final['code'],
                targetNamespace: $testTargetPath->targetNamespace,
                className: $shortClassName,
            );

            // On enregistre le code validé
            file_put_contents($testTargetPath->filePath, $cleanTestCode);

            $relativePath = str_replace($this->normalizedProjectDir . '/', '', $testTargetPath->filePath);
            $this->io->success(sprintf('Test %s généré avec succès dans : %s', $testType->label(), $relativePath));
            if ($testFileExisted) {
                $this->io->info([
                    'Le fichier existant a été mis à jour : inspectez les ajouts avec « git diff ».',
                    'Pour annuler : git restore ' . $relativePath,
                ]);
            }
            // Affiche le rapport des tests retirés de la livraison
            $this->reportRemovedTests($result);

            // Affiche les temps d'exécution
            $this->timeFormater->writeTo($this->io, $startTime, $startMicrotime);

            return Command::SUCCESS;
        } catch (PhpStanNotFoundException $e) {
            $this->io->error($e->getMessage());
            $this->io->note('Pour activer la validation statique, exécutez : composer require --dev phpstan/phpstan');
            $this->timeFormater->writeTo($this->io, $startTime, $startMicrotime);

            return Command::FAILURE;
        } catch (\JsonException $e) {
            $this->io->error('Erreur d\'analyse de la réponse JSON (PHPStan ou LLM) : ' . $e->getMessage());
            $this->io->note('Vérifiez que PHPStan fonctionne en l\'exécutant manuellement sur le projet.');
            $this->timeFormater->writeTo($this->io, $startTime, $startMicrotime);

            return Command::FAILURE;
        } catch (\Throwable $e) {
            $this->io->error('Erreur lors de la génération : ' . $e->getMessage());
            if ($this->io->isVerbose()) {
                $this->io->text(sprintf('%s levée dans %s:%d', $e::class, $e->getFile(), $e->getLine()));
                $this->io->text($e->getTraceAsString());
            }
            $this->timeFormater->writeTo($this->io, $startTime, $startMicrotime);

            return Command::FAILURE;
        }
    }

    private function confirmMerge(string $testFile): bool
    {
        $this->io->warning('Un fichier de test existe déjà pour cette classe : ' . basename($testFile));

        return $this->io->confirm('Voulez-vous lancer la fusion automatique par le LLM sur ce fichier existant ?', false);
    }

    /**
     * Vrai si le fichier n'a aucune modification hors de Git, ou si l'utilisateur accepte de l'écraser.
     */
    private function confirmUncommittedChanges(string $testFile): bool
    {
        $status = new Process(['git', 'status', '--porcelain', $testFile], $this->projectDir);
        $status->run();
        if ('' === trim($status->getOutput())) {
            return true;
        }
        $this->io->warning('Le fichier de test existant a des modifications non versionnées dans Git.');

        return $this->io->confirm('Voulez-vous continuer et écraser ces modifications ?', false);
    }

    /**
     * Livraison partielle : signale les tests retirés du fichier livré (le code de sortie reste 0).
     */
    private function reportRemovedTests(GenerationResult $result): void
    {
        if ([] === $result->removed) {
            return;
        }

        $names = array_map(static fn (array $item): string => $item['test'], $result->removed);

        $this->io->warning([
            sprintf('%d test(s) retiré(s) du fichier livré, car irréparable(s) : %s', count($names), implode(', ', $names)),
            sprintf('Rapport de revue : %s', $result->reviewPath ?? 'non écrit'),
        ]);
    }
}
