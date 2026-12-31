<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Mika\TestGeneratorBundle\Functional\Choice\LlmClientStepChooser;
use Mika\TestGeneratorBundle\Functional\Choice\StepChooserInterface;
use Mika\TestGeneratorBundle\Interceptor\ErrorInterceptorInterface;
use Mika\TestGeneratorBundle\Interceptor\Support\RepoMapProvider;
use Mika\TestGeneratorBundle\Interceptor\Support\SeedExtractor;
use Mika\TestGeneratorBundle\Interceptor\Support\TestPreFixerInterface;
use Mika\TestGeneratorBundle\Registry\ErrorInterceptorRegistry;
use Mika\TestGeneratorBundle\Resolver\SkillResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Symfony\AI\Platform\Platform;
use Mika\TestGeneratorBundle\Llm\SymfonyAiClient;
use Mika\TestGeneratorBundle\Llm\LlmClientFactory;
use Mika\TestGeneratorBundle\Llm\AiPlatformFactory;
use Mika\TestGeneratorBundle\Llm\LlmClientInterface;
use Mika\TestGeneratorBundle\PromptBuilder\TestPromptBuilderInterface;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        // Tout argument typé PhpParser\Parser d'un service de ce bundle reçoit le parseur du bundle
        ->bind(Parser::class, service('mika_test_generator.php_parser'));

    // 1. Tags automatiques appliqués à toutes les classes implémentant les interfaces du bundle
    $services->instanceof(LlmClientInterface::class)
        ->tag('mika_test_generator.llm_client');

    $services->instanceof(TestPromptBuilderInterface::class)
        ->tag('mika_test_generator.prompt_builder');

    $services->instanceof(ErrorInterceptorInterface::class)
        ->tag('mika_test_generator.error_interceptor');

    $services->instanceof(TestPreFixerInterface::class)
        ->tag('mika_test_generator.pre_fixer');

    // Création d'un alias explicite pour le choix (deux implémentations existent)
    $services->alias(StepChooserInterface::class, LlmClientStepChooser::class);

    // 2. Chargement automatique de toutes les classes PHP du bundle
    $services->load('Mika\\TestGeneratorBundle\\', '../src/*')
        ->exclude([
            '../src/{DependencyInjection,Dto,Enum,Exception,Resources,TestGeneratorBundle.php}',
            // Structures de données et visiteurs créés par `new` : ce ne sont jamais des services
            '../src/RepoMap/{RepoMap,EdgeCollector}.php',
            '../src/Interceptor/Support/{PhpUnitFailure,TypeErrorInfo,MockCountFinding}.php',
            '../src/Quality/{QualityViolation,QualityAnalysis}.php',
            // Classes qui ne sont pas des services
            '../src/Functional/{Dto,Enum,Exception,Runtime,Support}',
            '../src/Functional/Render/RenderOptions.php',
            '../src/Functional/Choice/LlmStepChooser.php',
        ]);

    // 3. Enregistrement du Registry d'intercepteurs avec l'itérateur tagué
    $services->set(ErrorInterceptorRegistry::class)
        ->arg('$interceptors', tagged_iterator('mika_test_generator.error_interceptor'));

    // 4. Configuration des clés d'environnement pour AiPlatformFactory
    $services->set(AiPlatformFactory::class)
        ->arg('$geminiKey', '%env(string:default::GEMINI_API_KEY)%')
        ->arg('$openAiKey', '%env(string:default::OPENAI_API_KEY)%')
        ->arg('$anthropicKey', '%env(string:default::ANTHROPIC_API_KEY)%')
        ->arg('$openRouterKey', '%env(string:default::OPENROUTER_API_KEY)%')
        ->arg('$ollamaUrl', '%env(string:default::OLLAMA_HOST)%');

    // 5. Enregistrement des plateformes Symfony AI pour le ServiceLocator
    $platforms = [
        'gemini' => 'createGeminiPlatform',
        'openai' => 'createOpenAiPlatform',
        'anthropic' => 'createAnthropicPlatform',
        'openrouter' => 'createOpenRouterPlatform',
        'ollama' => 'createOllamaPlatform',
    ];

    foreach ($platforms as $index => $method) {
        $services->set('mika_test_generator.ai_platform.' . $index, Platform::class)
            ->factory([service(AiPlatformFactory::class), $method])
            ->tag('mika_test_generator.ai_platform', ['index' => $index]);
    }

    // 6. Injection dans LlmClientFactory de l'itérateur tagué et binding explicite des variables d'environnement
    $services->set(LlmClientFactory::class)
        ->arg('$clients', tagged_iterator('mika_test_generator.llm_client'))
        ->arg('$defaultProvider', '%env(string:default::LLM_PROVIDER)%')
        ->arg('$defaultModel', '%env(string:default::LLM_MODEL)%');

    // 7. Injection des variables d'environnement dans SymfonyAiClient
    $services->set(SymfonyAiClient::class)
        ->arg('$defaultProvider', '%env(string:default::LLM_PROVIDER)%')
        ->arg('$defaultModel', '%env(string:default::LLM_MODEL)%');

    // 8. Analyse statique : parseur nikic/php-parser (id propre au bundle, pas de collision avec l'application)
    $services->set(ParserFactory::class);

    $services->set('mika_test_generator.php_parser', Parser::class)
        ->factory([service(ParserFactory::class), 'createForNewestSupportedVersion']);

    // 9. Skills : MIKA_DISABLE_NATIVE_SKILLS coupe les skills natifs (comparaison A/B) ; variable absente ou vide = skills actifs
    $services->set(SkillResolver::class)
        ->arg('$disableNativeSkills', '%env(bool:default::MIKA_DISABLE_NATIVE_SKILLS)%')
        ->arg('$disabledSkillFiles', '%env(string:default::MIKA_DISABLE_SKILL_FILES)%');

    // 10. Repo-map : construite à la demande et mise en cache (CacheInterface autowiré, soit cache.app)
    $services->set(RepoMapProvider::class)
        ->arg('$srcDir', '%kernel.project_dir%/src');

    $services->set(SeedExtractor::class)
        ->arg('$rootNamespace', 'App\\');
};
