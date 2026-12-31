<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Service;

use Mika\TestGeneratorBundle\Dto\GenerationResult;
use Mika\TestGeneratorBundle\Exception\TestCorrectionException;
use Mika\TestGeneratorBundle\Interceptor\Support\LateExpectationNormalizer;
use Mika\TestGeneratorBundle\Interceptor\Support\PreFixerChain;
use Mika\TestGeneratorBundle\Interceptor\Support\ProblemSignatures;
use Mika\TestGeneratorBundle\Interceptor\Support\ReportBlocks;
use Mika\TestGeneratorBundle\Llm\LlmClientFactory;
use Mika\TestGeneratorBundle\Llm\LlmClientInterface;
use Mika\TestGeneratorBundle\PromptBuilder\TestPromptBuilderInterface;
use Mika\TestGeneratorBundle\Quality\MethodPatcher;
use Mika\TestGeneratorBundle\Quality\PhpStanReport;
use Mika\TestGeneratorBundle\Quality\SoftAssertionCollector;
use Mika\TestGeneratorBundle\Quality\SoftAssertionRewriter;
use Mika\TestGeneratorBundle\Quality\TestQualityGate;
use Mika\TestGeneratorBundle\Util\UnifiedDiff;
use Mika\TestGeneratorBundle\Validator\PhpSyntaxValidator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Correction écartée : correcteur, raison du rejet, comparaison des problèmes avant et après.
 *
 * @phpstan-type RejectedFix array{0: string, 1: string, 2: array{
 *     disappeared: list<string>,
 *     appeared: list<string>,
 *     regressed: list<string>,
 *     before: int,
 *     after: int,
 *     signatures: list<string>,
 *     patch: string,
 * }}
 */
final class TestGenerator
{
    private const MAX_PHPUNIT_ATTEMPTS = 3;
    private const MAX_PHPSTAN_ATTEMPTS = 2;
    private const MAX_TEST_REPAIRS = 3; // tours de réparation test par test
    private const MAX_PREFIX_FAILURES = 3; // échecs consécutifs
    private const MAX_PREFIX_PASSES = 20; // Garde-fou absolu
    private ?string $baseline = null; // test existant en cours de fusion : la porte ne juge que le nouveau code.
    private string $runId = '';
    private ?string $firstAttemptPath = null; // première génération du run, lien entre traces
    /** @var array<string, int> */
    private array $stalls = []; // tours dont la réponse du LLM est identique à la version envoyée

    /**
     * @param iterable<TestPromptBuilderInterface> $promptBuilders
     */
    public function __construct(
        private readonly LlmClientFactory $llmFactory,
        private readonly PhpUnitTestRunner $testRunner,
        private readonly PhpSyntaxValidator $syntaxValidator,
        private readonly PhpStanRunner $phpStanRunner,
        private readonly PreFixerChain $preFixer,
        private readonly TestQualityGate $qualityGate,
        private readonly TestSnapshotStore $snapshots,
        private readonly MethodPatcher $patcher,
        #[AutowireIterator('mika_test_generator.prompt_builder')] private readonly iterable $promptBuilders, // Récupère toutes les classes portant ce tag
        #[Autowire('%kernel.project_dir%/var/tmp')] private readonly string $tmpDir = 'var/tmp',
        #[Autowire('%kernel.project_dir%/var/failed_tests')] private readonly string $failedTestsDir = 'var/failed_tests',
        #[Autowire('%env(bool:default::MIKA_TEST_TRACE)%')] private readonly bool $trace = false,
        #[Autowire('%env(bool:default::MIKA_DISABLE_SOFT_ASSERTIONS)%')] private readonly bool $disableSoftAssertions = false,
        private readonly Filesystem $filesystem = new Filesystem(),
        private readonly ?SoftAssertionCollector $softAssertions = null,
        private readonly ?LateExpectationNormalizer $lateExpectations = null,
    ) {
        if (!$this->filesystem->exists($this->tmpDir)) {
            $this->filesystem->mkdir($this->tmpDir);
        }
        if (!$this->filesystem->exists($this->failedTestsDir)) {
            $this->filesystem->mkdir($this->failedTestsDir);
        }
    }

    /**
     * Compatibilité (FixTestCommand) : renvoie uniquement le code, sans livraison partielle.
     *
     * @throws TestCorrectionException|\RuntimeException|\JsonException
     */
    public function generateForClass(
        string $classCode,
        string $filePath,
        string $fqcn,
        string $className,
        ?string $model = null,
        ?string $methodName = null,
        ?string $existingTestCode = null,
        ?string $specContent = null,
        string $type = 'unit',
        ?string $provider = null,
        ?string $startFromTestCode = null,
    ): string {
        return $this->generate(
            classCode: $classCode,
            filePath: $filePath,
            fqcn: $fqcn,
            className: $className,
            model: $model,
            methodName: $methodName,
            existingTestCode: $existingTestCode,
            specContent: $specContent,
            type: $type,
            provider: $provider,
            startFromTestCode: $startFromTestCode,
            allowPartial: false, // Mettre à true pour que llm:fix:test retire silencieusement les tests non verts
        )->code;
    }

    /**
     * @param callable(string): void|null $onProgress
     *
     * @throws TestCorrectionException|\RuntimeException|\JsonException
     */
    public function generate(
        string $classCode,
        string $filePath,
        string $fqcn,
        string $className,
        ?string $model = null,
        ?string $methodName = null,
        ?string $existingTestCode = null,
        ?string $specContent = null,
        string $type = 'unit',
        ?string $provider = null,
        ?string $startFromTestCode = null,
        bool $allowPartial = true,
        ?callable $onProgress = null,
    ): GenerationResult {
        $this->baseline = $existingTestCode;
        $this->runId = date('Y-m-d_H-i-s');
        $this->stalls = [];
        $this->firstAttemptPath = null;
        $client = $this->llmFactory->getClient();
        $targetModel = $model ?? $this->llmFactory->getDefaultModel();

        // Si une fixture de code en erreur est fournie, le prompt du fixer devient déterministe
        if (null !== $startFromTestCode) {
            // Reprise d'un test existant : le prompt du fixer remplacera ce message au premier échec
            $messages = [['role' => 'system', 'content' => '']];
        } else {
            // Sélection du builder approprié
            $builder = $this->getPromptBuilder($type);

            // Construction des messages via le builder
            $prompts = $builder->buildPrompt(
                classCode: $classCode,
                filePath: $filePath,
                fqcn: $fqcn,
                className: $className,
                methodName: $methodName,
                existingTestCode: $existingTestCode,
                specContent: $specContent,
                provider: $provider
            );

            // Construction du prompt
            $messages = [
                ['role' => 'system', 'content' => $prompts['system']],
                ['role' => 'user', 'content' => $prompts['user']],
            ];
        }

        $pending = $startFromTestCode; // code à évaluer au premier tour, sans appel LLM
        $testCode = '';
        $lastOutput = 'Aucun rapport PHPUnit généré.';

        // ==========================================
        // PHASE 1 : SYNTAXE + RUNNER PHPUNIT
        // ==========================================
        $phpunitAttempt = 0;
        $isPhpUnitValid = false;
        $repairDone = false; // un seul passage de réparation test par test
        $removed = [];
        $progress = $onProgress ?? static function (string $message): void {
        };

        while ($phpunitAttempt < self::MAX_PHPUNIT_ATTEMPTS) {
            ++$phpunitAttempt;

            $fromStart = null !== $pending;
            $testCode = $pending ?? $this->cleanLlmOutput($client->call($messages, $targetModel));
            $pending = null; // On s'assure qu'aucune fixture n'est réutilisée dans la boucle

            // Si MIKA_TEST_TRACE=1, on enregistre les sorties brutes du LLM (le code de départ n'en est pas une).
            if ($this->trace && !$fromStart) {
                $attemptPath = sprintf(
                    '%s/attempts/%s_%s_attempt%d.php',
                    rtrim($this->failedTestsDir, '/\\'), date('Y-m-d_H-i-s'), $className, $phpunitAttempt,
                );
                $this->filesystem->dumpFile($attemptPath, $testCode);
                $this->firstAttemptPath ??= $attemptPath;
            }

            // Validation de la syntaxe PHP
            $syntaxResult = $this->syntaxValidator->validate($testCode);

            if (!$syntaxResult->isValid) {
                $syntaxErrorOutput = sprintf(
                    'Erreur de syntaxe à la ligne %d: %s',
                    $syntaxResult->errorLine ?? 0,
                    $syntaxResult->errorMessage ?? 'Syntaxe PHP invalide'
                );

                $errorMessage = "ERREUR DE SYNTAXE PHP :\n" . $syntaxErrorOutput . "\n\n"
                    . 'Corrige immédiatement la syntaxe et renvoie le code PHP complet corrigé.';

                // On conserve le message d'erreur pour les logs
                $lastOutput = $errorMessage;

                // On met à jour le prompt
                $messages[] = ['role' => 'assistant', 'content' => $testCode];
                $messages[] = ['role' => 'user', 'content' => $errorMessage];

                continue;
            }

            // Exécution du test PHPUnit avec tentative de correction statique des namespaces
            $run = $this->runWithPreFix($testCode, $className);
            $testCode = $run['code'];
            $lastOutput = $run['output'];

            if ($run['valid']) {
                $isPhpUnitValid = true;
                break; // PHPUnit passe sans aucune erreur ni warning
            }

            // Premier run invalide : réparation test par test (une seule fois)
            if (!$repairDone) {
                $repairDone = true;

                $repair = $this->repairPerTest(
                    $client,
                    $targetModel,
                    $testCode,
                    $lastOutput,
                    $classCode,
                    $filePath,
                    $fqcn,
                    $className,
                    $provider,
                    $allowPartial,
                    $progress,
                );
                $testCode = $repair['code'];
                $lastOutput = $repair['output'];

                if (!$repair['fallback']) {
                    if ($repair['valid']) {
                        $isPhpUnitValid = true;
                        $removed = $repair['removed'];
                    }
                    break;
                }
                // fallback : la boucle historique reprend avec le code et le rapport renvoyés
            }

            // Utilisation du registre d'intercepteurs modulaires
            $this->prepareFixerIteration(
                $messages,
                $testCode,
                $lastOutput,
                $classCode,
                $filePath,
                $fqcn,
                $className,
                $provider
            );
        }

        if (!$isPhpUnitValid) {
            $savedPath = $this->saveFailedTest($className, $testCode, $lastOutput);
            throw new TestCorrectionException(
                sprintf(
                    'Impossible de générer un test valide (PHPUnit) pour %s. Sauvegardé dans : %s',
                    $className,
                    $savedPath
                )
            );
        }

        // ==========================================
        // PHASE 2 : ANALYSE STATIQUE PHPSTAN
        // ==========================================
        $greenCode = $testCode;   // dernière version validée par PHPUnit (fin de phase 1)
        $greenReport = null;      // rapport PHPStan de cette version
        $stanRepairDone = false; // un seul passage de réparation PHPStan test par test
        $phpstanAttempt = 0;

        while (true) { // bornée par les deux `break` sur MAX_PHPSTAN_ATTEMPTS
            ++$phpstanAttempt;

            $syntaxResult = $this->syntaxValidator->validate($testCode);
            if (!$syntaxResult->isValid) {
                $lastOutput = sprintf(
                    "ERREUR DE SYNTAXE PHP (PHPStan, ligne %d) :\n%s",
                    $syntaxResult->errorLine ?? 0,
                    $syntaxResult->errorMessage ?? 'Syntaxe invalide'
                );

                $messages[] = ['role' => 'assistant', 'content' => $testCode];
                $messages[] = [
                    'role' => 'user',
                    'content' => $lastOutput . "\n\nCorrige immédiatement la syntaxe et renvoie le code complet."
                ];

                // Si le nombre maximal de tentatives a été atteint, on sort de la boucle.
                if ($phpstanAttempt >= self::MAX_PHPSTAN_ATTEMPTS) {
                    break;
                }

                $rawTestCode = $client->call($messages, $targetModel);
                $testCode = $this->cleanLlmOutput($rawTestCode);
                continue;
            }

            $wasGreen = $testCode === $greenCode;
            $stan = $this->runPhpStanWithPreFix($testCode, $className);
            $testCode = $stan['code'];

            if ($wasGreen) {
                $greenReport = $stan['initial'];
            }

            if ($stan['success']) {
                if ($testCode === $greenCode) {
                    return $this->result($testCode, $removed, $className);
                }

                $run = $this->runWithPreFix($testCode, $className);
                $testCode = $run['code'];

                if ($run['valid']) {
                    return $this->result($testCode, $removed, $className);
                }

                $lastOutput = "RÉGRESSION PHPUNIT : ...\n\n" . $run['output'];
            } else {
                $lastOutput = "ERREUR D'ANALYSE STATIQUE (PHPStan) :\n" . $stan['output'];

                // Première erreur PHPStan : réparation test par test (une seule fois)
                if (!$stanRepairDone) {
                    $stanRepairDone = true;

                    $stanRepair = $this->repairStanPerTest(
                        $client,
                        $targetModel,
                        $testCode,
                        $stan['output'],
                        $classCode,
                        $filePath,
                        $fqcn,
                        $className,
                        $provider,
                        $allowPartial,
                        $progress,
                    );

                    if (!$stanRepair['fallback']) {
                        return $this->result($stanRepair['code'], [...$removed, ...$stanRepair['removed']], $className);
                    }
                    // fallback : la boucle historique continue avec le code et le rapport d'avant la réparation
                }
            }

            // Si le nombre maximal de tentatives a été atteint, on sort de la boucle.
            if ($phpstanAttempt >= self::MAX_PHPSTAN_ATTEMPTS) {
                break;
            }

            $this->prepareFixerIteration(
                $messages,
                $testCode,
                $lastOutput,
                $classCode,
                $filePath,
                $fqcn,
                $className,
                $provider
            );

            $testCode = $this->cleanLlmOutput($client->call($messages, $targetModel));
        }

        $savedPath = $this->saveFailedTest($className, $greenCode, $greenReport ?? $lastOutput);
        throw new TestCorrectionException(sprintf(
            'Échec PHPStan pour %s après %d tentatives. Sauvegardé dans : %s',
            $className,
            self::MAX_PHPSTAN_ATTEMPTS,
            $savedPath
        ));
    }

    /**
     * @return array{valid: bool, output: string}
     */
    private function runPhpUnit(string $testCode, string $className): array
    {
        $result = $this->testRunner->runTest($testCode, $className);

        $clean = preg_replace('/\x1b\[[0-?]*[ -\/]*[@-~]/', '', $result['output']) ?? '';
        $clean = str_replace(["\r\n", "\r"], "\n", $clean);
        $output = '' !== $clean ? $clean : 'Aucune sortie reçue de PHPUnit.';

        $hasWarnings = str_contains($output, 'PHP warning:') || str_contains($output, 'Warnings:');
        $quality = $this->qualityGate->report($testCode, $this->baseline);

        if ($result['success'] && $hasWarnings) {
            $output = "ERREUR DE VALIDATION (AVERTISSEMENT PHP DÉTECTÉ) :\n" . $output;
        }
        if (null !== $quality) {
            $output .= "\n\n" . $quality;
        }

        return ['valid' => $result['success'] && !$hasWarnings && null === $quality, 'output' => $output];
    }

    /**
     * Exécute PHPUnit avec correction statique
     *
     * @return array{valid: bool, output: string, code: string, applied: list<string>, rejected: list<RejectedFix>}
     */
    private function runWithPreFix(string $testCode, string $className): array
    {
        $testCode = $this->normalizeLateExpectations($testCode);
        $run = $this->runPhpUnit($testCode, $className);
        $problems = ProblemSignatures::of($run['output']);
        $seen = [sha1($testCode) => true];
        $skip = [];
        $applied = [];
        $failures = 0;
        $rejected = [];

        for ($pass = 0; !$run['valid'] && $pass < self::MAX_PREFIX_PASSES && $failures < self::MAX_PREFIX_FAILURES; ++$pass) {
            $step = $this->preFixer->apply($run['output'], $testCode, $skip);
            if (null === $step || isset($seen[sha1($step['code'])])) {
                break; // plus aucun correcteur applicable, ou retour à une version déjà vue (cycle)
            }
            $seen[sha1($step['code'])] = true;

            $next = $this->runPhpUnit($step['code'], $className);
            $after = ProblemSignatures::of($next['output']);

            $progress = $next['valid']
                || (ProblemSignatures::isComplete($next['output'])
                    && (!ProblemSignatures::isComplete($run['output'])
                        || ProblemSignatures::improves(
                            $problems, $after,
                            ProblemSignatures::assertions($run['output']),
                            ProblemSignatures::assertions($next['output']),
                        )));

            if ($progress) {
                $testCode = $step['code'];
                $run = $next;
                $problems = $after;
                $skip = [];          // le rapport a changé : tous les correcteurs redeviennent candidats
                $failures = 0;
                $applied[] = $step['fixer'];
                continue;
            }

            $delta = [
                ...ProblemSignatures::compare($problems, $after),
                'before' => \count($problems),
                'after' => \count($after),
                'signatures' => array_keys($problems),
                'patch' => UnifiedDiff::between($testCode, $step['code']),
            ];

            // Aucun problème résolu, ou régression : on garde le code précédent et on écarte ce correcteur (on affiche la raison du rejet).
            $reason = match (true) {
                !ProblemSignatures::isComplete($next['output']) => 'rapport incomplet après la correction (erreur fatale ou de syntaxe)',
                [] !== $delta['regressed'] => 'régression : un test sain est devenu rouge',
                default => 'aucun problème résolu',
            };
            $rejected[] = [$step['fixer'], $reason, $delta];
            $skip[] = $step['fixer'];
            ++$failures;
        }

        // Le runner a gardé l'instantané du dernier code exécuté, qui peut être un candidat rejeté : on rétablit celui du code retenu.
        $this->snapshots->save($className . 'DynamicTest.php', $testCode);

        // ['valid' => true, 'output' => 'OK', 'code' => '<?php …', 'applied' => '...']
        return [...$run, 'code' => $testCode, 'applied' => $applied, 'rejected' => $rejected];
    }

    /**
     * Remonte avant le QUAND les attentes déclarées après l'appel du SUT, sauf dans les tests déjà présents (mode fusion).
     * La différence est tracée avec MIKA_TEST_TRACE=1.
     */
    private function normalizeLateExpectations(string $testCode): string
    {
        if (null === $this->lateExpectations) {
            return $testCode;
        }

        $skip = null === $this->baseline ? [] : $this->patcher->names($this->baseline);
        $normalized = $this->lateExpectations->normalize($testCode, $skip);
        if (null === $normalized) {
            return $testCode;
        }

        if ($this->trace) {
            $this->filesystem->appendToFile(
                sprintf('%s/repairs/%s_late.log', rtrim($this->failedTestsDir, '/\\'), $this->runId),
                UnifiedDiff::between($testCode, $normalized) . "\n----\n",
            );
        }

        return $normalized;
    }

    /**
     * Exécute PHPStan
     *
     * @return array{success: bool, output: string}
     */
    private function runPhpStan(string $testCode, string $className): array
    {
        $tempFilePath = sprintf(
            '%s' . DIRECTORY_SEPARATOR . '%s_TempTest_%s.php',
            rtrim($this->tmpDir, '/\\'),
            $className,
            uniqid('', true)
        );

        try {
            $this->filesystem->dumpFile($tempFilePath, $testCode);

            return $this->phpStanRunner->analyze($tempFilePath);
        } finally {
            if ($this->filesystem->exists($tempFilePath)) {
                $this->filesystem->remove($tempFilePath);
            }
        }
    }

    /**
     * Exécute PHPStan avec correction statique
     *
     * @return array{success: bool, output: string, code: string, initial: string, applied: list<string>}
     */
    private function runPhpStanWithPreFix(string $testCode, string $className): array
    {
        $result = $this->runPhpStan($testCode, $className);
        $initial = $result['output']; // rapport du code tel que reçu
        $applied = [];

        for ($pass = 0; !$result['success'] && $pass < self::MAX_PREFIX_PASSES; ++$pass) {
            $step = $this->preFixer->apply($result['output'], $testCode);
            if (null === $step) {
                break;
            }
            $testCode = $step['code'];
            $applied[] = $step['fixer'];
            $result = $this->runPhpStan($testCode, $className);
        }

        return [
            ...$result, // étend le tableau ['success' => true, 'output' => '<php...'],
            'code' => $testCode, // et ajoute les clés
            'initial' => $initial,
            'applied' => $applied,
        ];
    }

    /**
     * @return array{valid: bool, output: string, phase: string}
     */
    public function check(string $testCode, string $className): array
    {
        // On s'assure qu'aucune valeur laissée par une géneration précédente ne fausse le contrôle.
        $this->baseline = null;

        $run = $this->runPhpUnit($testCode, $className);
        if (!$run['valid']) {
            $phpunitGreen = 1 === preg_match('/^OK\b/m', $run['output']) && str_contains($run['output'], 'ERREUR DE QUALITÉ');

            return [...$run, 'phase' => $phpunitGreen ? 'Qualité' : 'PHPUnit'];
        }

        $stan = $this->runPhpStan($testCode, $className);

        return ['valid' => $stan['success'], 'output' => $stan['output'], 'phase' => 'PHPStan'];
    }

    /**
     * Mode sans LLM : exécute PHPUnit puis PHPStan avec les pré-correcteurs, comme la boucle de génération.
     *
     * @return array{valid: bool, output: string, code: string, phase: string, applied: list<string>, rejected: list<RejectedFix>}
     */
    public function replay(string $testCode, string $className): array
    {
        // On s'assure qu'aucune valeur laissée par une géneration précédente ne fausse le contrôle.
        $this->baseline = null;

        $run = $this->runWithPreFix($testCode, $className);
        if (!$run['valid']) {
            return [...$run, 'phase' => 'PHPUnit'];
        }

        $stan = $this->runPhpStanWithPreFix($run['code'], $className);
        if ($stan['success'] && $stan['code'] !== $run['code']) {
            // un correctif PHPStan a modifié le test : PHPUnit doit le revalider
            $again = $this->runWithPreFix($stan['code'], $className);

            return [
                ...$again, // On place $again en premier pour que ses clés 'applied'/'rejected' soient écrasées
                'applied' => [...$run['applied'], ...$stan['applied'], ...$again['applied']],
                'rejected' => [...$run['rejected'], ...$again['rejected']],
                'phase' => 'PHPUnit',
            ];
        }

        return [
            'valid' => $stan['success'],
            'output' => $stan['output'],
            'code' => $stan['code'],
            'phase' => 'PHPStan',
            'applied' => [...$run['applied'], ...$stan['applied']],
            'rejected' => $run['rejected'],
        ];
    }

    /**
     * Interroge le registre d'intercepteurs pour enrichir le message du Fixer de manière modulaire.
     *
     * @param array<int, array{role: string, content: string}> $messages
     */
    private function prepareFixerIteration(
        array &$messages,
        string $testCode,
        string $lastOutput,
        string $classCode,
        string $filePath,
        string $fqcn,
        string $className,
        ?string $provider,
    ): void {
        $fixerBuilder = $this->getPromptBuilder('fixer');

        $fixerPrompts = $fixerBuilder->buildPrompt(
            classCode: $classCode,
            filePath: $filePath,
            fqcn: $fqcn,
            className: $className,
            existingTestCode: $testCode,
            specContent: $lastOutput,
            provider: $provider
        );

        $messages[0] = ['role' => 'system', 'content' => $fixerPrompts['system']];
        // Certaines API (Anthropic) exigent un premier message 'user', sans 'assistant'.
        if (\count($messages) > 1) {
            $messages[] = ['role' => 'assistant', 'content' => $testCode];
        }
        $messages[] = ['role' => 'user', 'content' => $fixerPrompts['user']];
    }

    /**
     * Méthode renommant les namespaced de la classe de test pour pointer vers le dossier temporaire
     */
    public function replaceDynamicHeadersInExistingTestCode(string $existingTestCode, string $targetNamespace, string $className): string
    {
        return str_replace(
            [sprintf('namespace %s;', $targetNamespace), sprintf('class %sTest', $className)],
            ['namespace App\Tests\Dynamic;', sprintf('class %sDynamicTest', $className)],
            $existingTestCode
        );
    }

    /**
     * Méthode renommant les namespaces de la classe de test pour pointer vers le dossier 'tests'
     */
    public function  replaceDynamicHeadersInTestCode(string $testCode, string $targetNamespace, string $className): string
    {
        return str_replace(
            ['namespace App\Tests\Dynamic;', sprintf('class %sDynamicTest', $className)],
            [sprintf('namespace %s;', $targetNamespace), sprintf('class %sTest', $className)],
            $testCode
        );
    }

    /**
     * Copie dans le dossier 'var' les sorties en erreur générées par le LLM afin d'en permettre l'analyse
     */
    private function saveFailedTest(string $className, string $testCode, ?string $failureOutput): string
    {
        $date = (new \DateTimeImmutable())->format('Y-m-d_H-i-s');
        $filename = sprintf('%s_%s_FailedTest.php', $date, $className);
        $logFilename = sprintf('%s_%s_FailedTest.log', $date, $className);

        $normalizedDir = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $this->failedTestsDir), DIRECTORY_SEPARATOR);
        $targetPath = $normalizedDir . DIRECTORY_SEPARATOR . $filename;
        $logPath = $normalizedDir . DIRECTORY_SEPARATOR . $logFilename;

        $this->filesystem->dumpFile($targetPath, $testCode);
        if (null !== $failureOutput) {
            $this->filesystem->dumpFile($logPath, $failureOutput);
        }

        return $targetPath;
    }

    private function cleanLlmOutput(string $rawCode): string
    {
        if (preg_match('/```(?:php)?\s*(.*?)\s*```/s', $rawCode, $matches)) {
            $rawCode = $matches[1];
        }
        $cleanCode = trim($rawCode);
        $cleanCode = preg_replace('/^```(?:php)?/i', '', $cleanCode);
        $cleanCode = preg_replace('/```$/', '', $cleanCode);

        return trim($cleanCode);
    }

    /**
     * Retourne la première instance avec le tag répondant au type de prompt.
     */
    private function getPromptBuilder(string $type): TestPromptBuilderInterface
    {
        foreach ($this->promptBuilders as $builder) {
            if ($builder->supports($type)) {
                return $builder;
            }
        }

        throw new \InvalidArgumentException(sprintf('Aucun prompt builder trouvé pour le type "%s".', $type));
    }

    /**
     * Réparation test par test : le LLM ne renvoie que la méthode en échec, remplacée par AST.
     * Les tests encore en échec après MAX_TEST_REPAIRS tours sont retirés (livraison partielle).
     *
     * @param callable(string): void $progress
     *
     * @return array{valid: bool, fallback: bool, code: string, output: string, removed: list<array{test: string, attempts: int, report: string, code: string}>}
     */
    private function repairPerTest(
        LlmClientInterface $client,
        string $model,
        string $testCode,
        string $output,
        string $classCode,
        string $filePath,
        string $fqcn,
        string $className,
        ?string $provider,
        bool $allowPartial,
        callable $progress,
    ): array {
        $builder = $this->getPromptBuilder('method_fixer');
        $attempts = [];

        for ($round = 1; $round <= self::MAX_TEST_REPAIRS; ++$round) {
            $failing = $this->failingTests($testCode, $output);
            if ([] === $failing) {
                // Plus aucun test attribuable (erreur fatale, problème de classe) : boucle historique
                return $this->repairOutcome(false, true, $testCode, $output);
            }

            $failing = $this->withAllAssertions($testCode, $className, $failing);

            $candidate = $testCode;
            foreach ($failing as $name => $report) {
                $attempts[$name] = ($attempts[$name] ?? 0) + 1;
                $progress(sprintf('Réparation de %s (tour %d/%d)', $name, $round, self::MAX_TEST_REPAIRS));

                $candidate = $this->rewriteTest(
                    $client,
                    $model,
                    $builder,
                    $name,
                    $report,
                    $testCode,
                    $candidate,
                    $classCode,
                    $filePath,
                    $fqcn,
                    $className,
                    $provider,
                    round: $round,
                    phase: 'PHPUnit',
                );
            }

            if ($candidate === $testCode || !$this->syntaxValidator->validate($candidate)->isValid) {
                continue; // rien de neuf à exécuter : tour suivant sans relancer PHPUnit
            }

            $run = $this->runWithPreFix($candidate, $className);
            $testCode = $run['code'];
            $output = $run['output'];

            if ($run['valid']) {
                return $this->repairOutcome(true, false, $testCode, $output);
            }
        }

        // Il reste des tests en échec après les tours
        $failing = $this->failingTests($testCode, $output);
        if ([] === $failing || !$allowPartial || $this->touchesBaseline(array_keys($failing))) {
            return $this->repairOutcome(false, true, $testCode, $output);
        }

        $removed = [];
        foreach ($failing as $name => $report) {
            $removed[] = [
                'test' => $name,
                'attempts' => $attempts[$name] ?? 0,
                'report' => $report,
                'code' => $this->patcher->extract($testCode, $name),
            ];
        }
        $stripped = $this->patcher->remove($testCode, array_keys($failing));
        $progress(sprintf('Retrait de %d test(s) irréparable(s)', count($removed)));

        $run = $this->runWithPreFix($stripped, $className);
        if (!$run['valid']) {
            // Dépendances partagées, plus aucun test… : on revient au code d'avant le retrait
            return $this->repairOutcome(false, true, $testCode, $output);
        }

        return $this->repairOutcome(true, false, $run['code'], $run['output'], $removed);
    }

    /**
     * Demande au LLM de réécrire une seule méthode de test (conversation neuve) et la remplace dans $candidate.
     * Réponse inutilisable (méthode absente ou renommée, remplacement invalide) : $candidate est rendu inchangé.
     */
    private function rewriteTest(
        LlmClientInterface $client,
        string $model,
        TestPromptBuilderInterface $builder,
        string $name,
        string $report,
        string $testCode,
        string $candidate,
        string $classCode,
        string $filePath,
        string $fqcn,
        string $className,
        ?string $provider,
        int $round,
        string $phase,
    ): string {
        // La classe passée au prompt est celle du dernier run : les numéros de ligne du rapport y correspondent.
        $prompts = $builder->buildPrompt(
            classCode: $classCode,
            filePath: $filePath,
            fqcn: $fqcn,
            className: $className,
            methodName: $name,
            existingTestCode: $testCode,
            specContent: $report,
            provider: $provider,
        );

        $answer = $this->cleanLlmOutput($client->call([
            ['role' => 'system', 'content' => $prompts['system']],
            ['role' => 'user', 'content' => $prompts['user']],
        ], $model));

        $method = $this->patcher->fromAnswer($answer, $name);
        $patched = null === $method ? null : $this->patcher->replace($candidate, $name, $method);

        if ($this->trace) {
            $this->traceRepair($phase, $round, $className, $name, $prompts, $answer, $method, $patched, $candidate, $testCode);
        }

        return $patched ?? $candidate;
    }

    /**
     * @param array{system: string, user: string} $prompts
     */
    private function traceRepair(
        string $phase,
        int $round,
        string $className,
        string $test,
        array $prompts,
        string $answer,
        ?string $method,
        ?string $patched,
        string $candidate,
        string $testCode,
    ): void {
        $same = null !== $method
            && preg_replace('/\s+/', '', $method) === preg_replace('/\s+/', '', (string) $this->patcher->extract($testCode, $test));

        // Incrémente le compteur de tour perdu (réponse identique du LLM).
        if ($same) {
            $this->stalls[$test] = ($this->stalls[$test] ?? 0) + 1;
        }

        $outcome = match (true) {
            $same => 'réponse identique à la version envoyée',
            null === $method => 'réponse inutilisable (méthode absente ou renommée)',
            null === $patched => 'remplacement refusé par MethodPatcher',
            $patched === $candidate => 'remplacement sans effet (fichier inchangé)',
            default => 'méthode remplacée',
        };

        $lines = [
            sprintf('# %s : %s, %s tour %d', $className, $test, $phase, $round),
            '',
            sprintf('Run : %s', $this->runId),
            sprintf('Première passe : %s', $this->firstAttemptPath ?? '(fixture de départ)'),
            sprintf('Résultat : %s', $outcome),
            '',
            '## Message système',
            '',
            $this->fenced($prompts['system'], 'text'),
            '',
            '## Message utilisateur (rapport, indices, code)',
            '',
            $this->fenced($prompts['user'], 'text'),
            '',
            '## Réponse du LLM',
            '',
            $this->fenced($answer, 'php'),
            '',
        ];

        $this->filesystem->dumpFile(sprintf(
            '%s/repairs/%s_%s_%s_%s_r%d.md',
            rtrim($this->failedTestsDir, '/\\'), $this->runId, $className, $test, $phase, $round,
        ), implode("\n", $lines));
    }

    /**
     * Réparation PHPStan test par test : mêmes tours et mêmes retraits que repairPerTest(), le rapport vient de PHPStan.
     * Chaque candidat repasse PHPStan puis PHPUnit : une correction qui casse l'exécution est réparée au tour suivant
     * avec le rapport PHPUnit. Fallback (boucle historique, depuis le code d'origine) si une erreur n'est pas
     * rattachable à un test, si un test de la baseline est en cause, en mode strict, ou si le retrait ne suffit pas.
     *
     * @param callable(string): void $progress
     *
     * @return array{fallback: bool, code: string, removed: list<array{test: string, attempts: int, report: string, code: string}>}
     */
    private function repairStanPerTest(
        LlmClientInterface $client,
        string $model,
        string $testCode,
        string $output,
        string $classCode,
        string $filePath,
        string $fqcn,
        string $className,
        ?string $provider,
        bool $allowPartial,
        callable $progress,
    ): array {
        $failing = $this->stanFailingTests($testCode, $output);
        if ([] === $failing) {
            return ['fallback' => true, 'code' => $testCode, 'removed' => []];
        }

        $builder = $this->getPromptBuilder('method_fixer');
        $current = $testCode; // dernier code évalué : $failing est son rapport
        $attempts = [];

        for ($round = 1; $round <= self::MAX_TEST_REPAIRS; ++$round) {
            $candidate = $current;
            foreach ($failing as $name => $report) {
                $attempts[$name] = ($attempts[$name] ?? 0) + 1;
                $progress(sprintf('Réparation de %s (tour %d/%d)', $name, $round, self::MAX_TEST_REPAIRS));

                $candidate = $this->rewriteTest(
                    $client,
                    $model,
                    $builder,
                    $name,
                    $report,
                    $current,
                    $candidate,
                    $classCode,
                    $filePath,
                    $fqcn,
                    $className,
                    $provider,
                    round: $round,
                    phase: 'PHPStan',
                );
            }

            if ($candidate === $current || !$this->syntaxValidator->validate($candidate)->isValid) {
                continue; // rien de neuf à analyser : tour suivant
            }

            $check = $this->assessStanCandidate($candidate, $className);
            if ($check['valid']) {
                return ['fallback' => false, 'code' => $check['code'], 'removed' => []];
            }
            if ([] === $check['failing']) {
                return ['fallback' => true, 'code' => $testCode, 'removed' => []]; // plus rattachable à un test
            }

            $current = $check['code'];
            $failing = $check['failing'];
        }

        if (!$allowPartial || $this->touchesBaseline(array_keys($failing))) {
            return ['fallback' => true, 'code' => $testCode, 'removed' => []];
        }

        $removed = [];
        foreach ($failing as $name => $report) {
            $removed[] = [
                'test' => $name,
                'attempts' => $attempts[$name] ?? 0,
                'report' => $report,
                'code' => $this->patcher->extract($current, $name),
            ];
        }
        $progress(sprintf('Retrait de %d test(s) irréparable(s)', count($removed)));

        $check = $this->assessStanCandidate($this->patcher->remove($current, array_keys($failing)), $className);
        if (!$check['valid']) {
            return ['fallback' => true, 'code' => $testCode, 'removed' => []];
        }

        return ['fallback' => false, 'code' => $check['code'], 'removed' => $removed];
    }

    /**
     * PHPStan puis PHPUnit sur un candidat. Valide si les deux passent ; sinon, les tests à réparer avec le
     * rapport de l'outil qui a échoué (liste vide : l'échec n'est pas rattachable à un test).
     *
     * @return array{valid: bool, code: string, failing: array<string, string>}
     */
    private function assessStanCandidate(string $code, string $className): array
    {
        $stan = $this->runPhpStanWithPreFix($code, $className);
        if (!$stan['success']) {
            return [
                'valid' => false,
                'code' => $stan['code'],
                'failing' => $this->stanFailingTests($stan['code'], $stan['output']),
            ];
        }

        $run = $this->runWithPreFix($stan['code'], $className);
        if (!$run['valid']) {
            return [
                'valid' => false,
                'code' => $run['code'],
                'failing' => $this->failingTests($run['code'], $run['output']),
            ];
        }

        return ['valid' => true, 'code' => $run['code'], 'failing' => []];
    }

    /**
     * Tests dont le rapport PHPStan désigne une ligne. Vide dès qu'une erreur est hors d'une méthode de test
     * (propriété, setUp(), import) : on ne sait pas la réparer test par test.
     *
     * @return array<string, string> nom du test => rapport
     */
    private function stanFailingTests(string $testCode, string $output): array
    {
        $split = PhpStanReport::byTest($output, $this->patcher->testRanges($testCode));
        if ([] !== $split['unattributed']) {
            return [];
        }

        return array_map(
            static fn (string $lines): string => "ERREUR D'ANALYSE STATIQUE (PHPStan) :\n" . $lines,
            $split['tests'],
        );
    }

    /**
     * Tests de la classe qui échouent dans ce rapport, avec leur rapport (hors tests ignorés ou incomplets).
     *
     * @return array<string, string> nom du test => rapport
     */
    private function failingTests(string $testCode, string $output): array
    {
        $byTest = array_intersect_key(
            ReportBlocks::byTest($output, includeSkipped: false),
            array_flip($this->patcher->names($testCode)),
        );

        $reports = [];
        foreach ($byTest as $name => $blocks) {
            $reports[(string) $name] = implode("\n\n", (array) $blocks);
        }

        return $reports;
    }

    /**
     * Ajoute au rapport de chaque test en échec d'assertion la liste de toutes ses assertions fausses (une seule exécution).
     *
     * @param array<string, string> $failing nom du test => rapport
     *
     * @return array<string, string>
     */
    private function withAllAssertions(string $testCode, string $className, array $failing): array
    {
        $trace = function (string $line): void {
            if ($this->trace) {
                $this->filesystem->appendToFile(
                    sprintf('%s/repairs/%s_soft.log', rtrim($this->failedTestsDir, '/\\'), $this->runId),
                    $line . "\n",
                );
            }
        };

        if ($this->disableSoftAssertions || null === $this->softAssertions) {
            $trace('collecteur inactif : ' . ($this->disableSoftAssertions ? 'désactivé par MIKA_DISABLE_SOFT_ASSERTIONS' : 'non injecté (null)'));

            return $failing;
        }

        $assertions = array_keys(array_filter($failing, static fn (string $report): bool => str_contains($report, 'Failed asserting that')));
        if ([] === $assertions) {
            $trace('aucun rapport « Failed asserting that » parmi : ' . implode(', ', array_keys($failing)));

            return $failing;
        }

        $found = $this->softAssertions->collect(
            $testCode,
            $className,
            $assertions,
            static function (string $output, ?string $error) use ($trace, $assertions): void {
                $trace(sprintf(
                    "exécution assouplie de %s : erreur = %s\n%s\n----",
                    implode(', ', $assertions), $error ?? '-', mb_substr($output, 0, 4000)
                    )
                );
            },
        );

        foreach ($found as $name => $items) {
            $trace(sprintf('%s : %d assertion(s) relevée(s)', $name, \count($items)));
            if (\count($items) > 1 && isset($failing[$name])) {
                $failing[$name] .= "\n\n" . SoftAssertionRewriter::render($items);
            }
        }

        return $failing;
    }

    /**
     * Un test déjà présent dans le fichier existant (mode fusion) n'est jamais retiré.
     *
     * @param list<string> $names
     */
    private function touchesBaseline(array $names): bool
    {
        if (null === $this->baseline) {
            return false;
        }

        return [] !== array_intersect($names, $this->patcher->names($this->baseline));
    }

    /**
     * @param list<array{test: string, attempts: int, report: string, code: string}> $removed
     *
     * @return array{valid: bool, fallback: bool, code: string, output: string, removed: list<array{test: string, attempts: int, report: string, code: string}>}
     */
    private function repairOutcome(bool $valid, bool $fallback, string $code, string $output, array $removed = []): array
    {
        return ['valid' => $valid, 'fallback' => $fallback, 'code' => $code, 'output' => $output, 'removed' => $removed];
    }

    /**
     * @param list<array{test: string, attempts: int, report: string, code: string}> $removed
     */
    private function result(string $code, array $removed, string $className): GenerationResult
    {
        $reviewPath = [] === $removed ? null : $this->writeReviewReport($className, $removed);

        if ($this->trace) {
            $this->filesystem->dumpFile(
                sprintf('%s/repairs/%s_%s_run.md', rtrim($this->failedTestsDir, '/\\'), $this->runId, $className),
                implode("\n", [
                    sprintf('Première passe : %s', $this->firstAttemptPath ?? '(fixture de départ)'),
                    sprintf('Rapport de revue : %s', $reviewPath ?? '(aucun test retiré)'),
                    sprintf('Tests retirés : %s', [] === $removed ? '-' : implode(', ', array_column($removed, 'test'))),
                    sprintf('Réponses identiques à la version envoyée : %s', [] === $this->stalls
                        ? '-'
                        : implode(', ', array_map(static fn (string $t, int $n): string => $t . ' ×' . $n, array_keys($this->stalls), $this->stalls))),
                    '',
                ]),
            );
        }

        return new GenerationResult($code, $removed, $reviewPath);
    }

    /**
     * Écrit var/failed_tests/review/<date>_<Classe>.md (dossier ignoré par benchmark et compare).
     *
     * @param list<array{test: string, attempts: int, report: string, code: string}> $removed
     */
    private function writeReviewReport(string $className, array $removed): string
    {
        $lines = [
            sprintf('# Tests à revoir : %s', $className),
            '',
            '> **Ces tests ne figurent PAS dans le fichier livré.** Ils sont restés en échec après la réparation test par test et ont été retirés.',
            '',
        ];

        foreach ($removed as $item) {
            $lines[] = sprintf('## %s', $item['test']);
            $lines[] = '';
            $lines[] = sprintf('Tentatives de réparation : %d', $item['attempts']);
            $lines[] = '';
            $lines[] = 'Dernier rapport :';
            $lines[] = '';
            $lines[] = $this->fenced($item['report'], 'text');
            $lines[] = '';
            $lines[] = 'Dernière version :';
            $lines[] = '';
            $lines[] = $this->fenced($item['code'], 'php');
            $lines[] = '';
        }

        $path = sprintf(
            '%s/review/%s_%s.md',
            rtrim($this->failedTestsDir, '/\\'),
            date('Y-m-d_H-i-s'),
            $className,
        );
        $this->filesystem->dumpFile($path, implode("\n", $lines));

        return $path;
    }

    /**
     * Bloc de code Markdown dont la clôture est plus longue que toute suite de guillemets obliques du contenu.
     */
    private function fenced(string $content, string $language): string
    {
        $longest = 0;
        if (preg_match_all('/`+/', $content, $matches) > 0) {
            $longest = max(array_map('strlen', $matches[0]));
        }
        $fence = str_repeat('`', max(3, $longest + 1));

        return $fence . $language . "\n" . rtrim($content) . "\n" . $fence;
    }
}
