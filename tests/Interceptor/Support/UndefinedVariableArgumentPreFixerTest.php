<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor\Support;

use Mika\TestGeneratorBundle\Interceptor\Support\CallArgumentLocator;
use Mika\TestGeneratorBundle\Interceptor\Support\SourceSpan;
use Mika\TestGeneratorBundle\Interceptor\Support\UndefinedVariableArgumentPreFixer;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\Contract;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\Dependency;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\Mutable;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(UndefinedVariableArgumentPreFixer::class)]
#[UsesClass(CallArgumentLocator::class)]
#[UsesClass(SourceSpan::class)]
final class UndefinedVariableArgumentPreFixerTest extends TestCase
{
    private const CALL = '$consumer->consume($mutable);';
    private const CREATION = '$mutable = new \\' . Mutable::class . '();';

    #[Test]
    public function testLaVariableJamaisAffecteeEstCreeeAvantLAppel(): void
    {
        self::assertSame(
            self::testCode(self::CREATION, self::CALL),
            $this->fixer()->fix(self::report(line: 7), self::testCode(self::CALL)),
        );
    }

    #[Test]
    public function testLaCreationPrecedeLaPremiereUtilisation(): void
    {
        // ÉTANT DONNÉ une variable déjà lue avant l'appel en erreur
        $code = self::testCode('$consumer = new Consumer();', '$mutable->setLabel(\'x\');', self::CALL);

        // QUAND le correcteur s'applique
        $fixed = $this->fixer()->fix(self::report(line: 9), $code);

        // ALORS elle est créée avant sa première lecture
        self::assertSame(
            self::testCode('$consumer = new Consumer();', self::CREATION, '$mutable->setLabel(\'x\');', self::CALL),
            $fixed,
        );
    }

    #[Test]
    public function testDeuxErreursSurLaMemeVariableNeLaCreentQuUneFois(): void
    {
        $code = self::testCode(self::CALL, self::CALL);

        self::assertSame(
            self::testCode(self::CREATION, self::CALL, self::CALL),
            $this->fixer()->fix(self::report(line: 7) . "\n" . self::report(line: 8), $code),
        );
    }

    #[DataProvider('provideAssignments')]
    #[Test]
    public function testUneVariableDejaDefinieResteIntacte(string $assignment): void
    {
        self::assertNull($this->fixer()->fix(self::report(line: 8), self::testCode($assignment, self::CALL)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAssignments(): iterable
    {
        yield 'affectation' => ['$mutable = $repository->find(1);'];
        yield 'affectation par référence' => ['$mutable = &$other;'];
        yield 'affectation composée' => ['$mutable ??= $other;'];
        yield 'déstructuration' => ['[$mutable, $other] = $pair;'];
        yield 'valeur de boucle' => ['foreach ($all as $mutable) {}'];
        yield 'clé de boucle' => ['foreach ($all as $mutable => $value) {}'];
        yield 'exception capturée' => ['try {} catch (\Exception $mutable) {}'];
        yield 'variable globale' => ['global $mutable;'];
        yield 'variable statique' => ['static $mutable;'];
    }

    #[Test]
    public function testUnParametreDuTestResteIntact(): void
    {
        $code = str_replace('testConsume()', 'testConsume($mutable)', self::testCode(self::CALL));

        self::assertNull($this->fixer()->fix(self::report(line: 7), $code));
    }

    #[DataProvider('provideTypesThatCannotBeCreated')]
    #[Test]
    public function testUnTypeNonInstanciableSansArgumentResteIntact(string $type): void
    {
        self::assertNull($this->fixer()->fix(self::report(line: 7, type: $type), self::testCode(self::CALL)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTypesThatCannotBeCreated(): iterable
    {
        yield 'argument obligatoire' => [Dependency::class];
        yield 'contrat' => [Contract::class];
        yield 'union' => [Mutable::class . '|string'];
        yield 'classe inconnue' => ['App\Unknown'];
    }

    #[DataProvider('provideOtherArguments')]
    #[Test]
    public function testUnArgumentQuiNEstPasUneVariableSimpleResteIntact(string $statement): void
    {
        self::assertNull($this->fixer()->fix(self::report(line: 7), self::testCode($statement)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOtherArguments(): iterable
    {
        yield 'null littéral' => ['$consumer->consume(null);'];
        yield 'propriété' => ['$consumer->consume($this->mutable);'];
        yield 'variable dynamique' => ['$consumer->consume($$name);'];
        yield 'code invalide' => ['$consumer->consume('];
    }

    private function fixer(): UndefinedVariableArgumentPreFixer
    {
        return new UndefinedVariableArgumentPreFixer(
            (new ParserFactory())->createForNewestSupportedVersion(),
            new CallArgumentLocator(),
        );
    }

    private static function report(int $line, string $type = Mutable::class): string
    {
        return sprintf(
            'TypeError: App\Consumer::consume(): Argument #1 ($mutable) must be of type %s, null given, called in /app/tests/Dynamic/ConsumerDynamicTest.php on line %d',
            $type,
            $line,
        );
    }

    private static function testCode(string ...$statements): string
    {
        $body = implode("\n        ", $statements);

        return <<<PHP
            <?php

            final class ConsumerDynamicTest extends TestCase
            {
                public function testConsume(): void
                {
                    $body
                }
            }
            PHP;
    }
}
