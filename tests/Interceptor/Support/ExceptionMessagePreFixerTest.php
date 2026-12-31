<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor\Support;

use Mika\TestGeneratorBundle\Interceptor\Support\ExceptionMessagePreFixer;
use Mika\TestGeneratorBundle\Reflection\ThrownMessages;
use Mika\TestGeneratorBundle\Resolver\CoveredClassReader;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\RuntimeThrower;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\ShortMessageThrower;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\Thrower;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExceptionMessagePreFixer::class)]
#[UsesClass(ThrownMessages::class)]
#[UsesClass(CoveredClassReader::class)]
final class ExceptionMessagePreFixerTest extends TestCase
{
    private const ACTUAL = 'Le dossier #12 n\'est rattaché à aucun utilisateur.';

    #[Test]
    public function testLeMessageInventeEstRemplaceParLePlusLongFragmentFixe(): void
    {
        // ÉTANT DONNÉ un message attendu que le SUT ne lève jamais, son message réel contenant un identifiant
        $code = self::testCode(Thrower::class, '\'Dossier introuvable\'');

        // QUAND le correcteur s'applique
        $fixed = $this->fixer()->fix(self::report(self::ACTUAL, 'Dossier introuvable'), $code);

        // ALORS le test attend la partie du message qui ne dépend pas de l'identifiant, l'autre test est intact
        self::assertSame(self::testCode(Thrower::class, '\'n\\\'est rattaché à aucun utilisateur.\''), $fixed);
    }

    #[Test]
    public function testUnFragmentFixeTropCourtLaisseLaPlaceAuMessageEntier(): void
    {
        // ÉTANT DONNÉ un message réel dont la seule partie fixe est « Code »
        $code = self::testCode(ShortMessageThrower::class, '\'inconnu\'');

        // QUAND le correcteur s'applique
        $fixed = $this->fixer()->fix(self::report('Code 12', 'inconnu'), $code);

        // ALORS le message complet est attendu, « Code » seul serait trop vague
        self::assertSame(self::testCode(ShortMessageThrower::class, '\'Code 12\''), $fixed);
    }

    #[Test]
    public function testUnRapportAuxFinsDeLigneWindowsEstReconnu(): void
    {
        $report = str_replace("\n", "\r\n", self::report('autre', 'inconnu'));

        self::assertSame(
            self::testCode(RuntimeThrower::class, '\'autre\''),
            $this->fixer()->fix($report, self::testCode(RuntimeThrower::class, '\'inconnu\'')),
        );
    }

    #[DataProvider('provideUnfixableCases')]
    #[Test]
    public function testNeToucheARienSansCorrespondanceCertaine(string $report, string $code): void
    {
        self::assertNull($this->fixer()->fix($report, $code));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideUnfixableCases(): iterable
    {
        $code = self::testCode(Thrower::class, '\'Dossier introuvable\'');

        yield 'message réel étranger au SUT' => [self::report('Connexion refusée', 'Dossier introuvable'), $code];
        yield 'test absent du code' => [self::report(self::ACTUAL, 'Dossier introuvable', 'testUnknown'), $code];
        yield 'message attendu différent dans le code' => [self::report(self::ACTUAL, 'Autre message'), $code];
        yield 'message attendu dans une variable' => [self::report(self::ACTUAL, 'Dossier introuvable'), self::testCode(Thrower::class, '$message')];
        yield 'classe testée inconnue' => [self::report(self::ACTUAL, 'Dossier introuvable'), self::testCode('App\Unknown', '\'Dossier introuvable\'')];
        yield 'aucun échec' => ['OK (1 test, 1 assertion)', $code];
        yield 'code invalide' => [self::report(self::ACTUAL, 'Dossier introuvable'), $code . ' {'];
    }

    private function fixer(): ExceptionMessagePreFixer
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        return new ExceptionMessagePreFixer($parser, new CoveredClassReader(), new ThrownMessages($parser));
    }

    private static function report(string $actual, string $expected, string $test = 'testRun'): string
    {
        return "1) App\\Tests\\Dynamic\\ThrowerDynamicTest::$test\n"
            . "Failed asserting that exception message '$actual' contains '$expected'.\n";
    }

    private static function testCode(string $sut, string $message): string
    {
        return <<<PHP
            <?php

            #[CoversClass(\\$sut::class)]
            final class ThrowerDynamicTest extends TestCase
            {
                public function testRun(): void
                {
                    \$this->expectException(\LogicException::class);
                    \$this->expectExceptionMessage($message);
                    \$this->sut->run(12);
                }

                public function testOther(): void
                {
                    \$this->expectExceptionMessage('Dossier introuvable');
                }
            }
            PHP;
    }
}
