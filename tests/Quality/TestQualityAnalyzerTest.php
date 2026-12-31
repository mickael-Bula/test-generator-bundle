<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Quality;

use Mika\TestGeneratorBundle\Interceptor\Support\SourceSpan;
use Mika\TestGeneratorBundle\Quality\CommentPolicy;
use Mika\TestGeneratorBundle\Quality\QualityAnalysis;
use Mika\TestGeneratorBundle\Quality\QualityViolation;
use Mika\TestGeneratorBundle\Quality\TestQualityAnalyzer;
use Mika\TestGeneratorBundle\Resolver\CoveredClassReader;
use Mika\TestGeneratorBundle\Tests\Reflection\Fixture\OrderWorkflow;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TestQualityAnalyzer::class)]
#[UsesClass(CommentPolicy::class)]
#[UsesClass(CoveredClassReader::class)]
#[UsesClass(QualityAnalysis::class)]
#[UsesClass(QualityViolation::class)]
#[UsesClass(SourceSpan::class)]
final class TestQualityAnalyzerTest extends TestCase
{
    #[DataProvider('provideTrivialAssertions')]
    #[Test]
    public function testUneAssertionSurDesConstantesNeVerifieRien(string $body): void
    {
        self::assertSame([QualityViolation::TRIVIAL_ONLY], $this->rules(self::testCode($body)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTrivialAssertions(): iterable
    {
        yield 'booléen' => ['self::assertTrue(true);'];
        yield 'appel d\'instance' => ['$this->assertSame(1, 1);'];
        yield 'nombre négatif' => ['self::assertSame(-1.5, -1.5);'];
        yield 'nom de classe' => ['self::assertSame(Order::class, Order::class);'];
        yield 'tableau vide' => ['self::assertSame([], []);'];
        yield 'tableau de constantes' => ['self::assertSame([1, \'a\' => [true]], [1, \'a\' => [true]]);'];
        yield 'type d\'un objet créé dans le test' => ['$order = new Order(); self::assertInstanceOf(Order::class, $order);'];
    }

    #[DataProvider('provideRealChecks')]
    #[Test]
    public function testUneVraieVerificationNEstPasSignalee(string $body): void
    {
        self::assertSame([], $this->rules(self::testCode($body)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRealChecks(): iterable
    {
        yield 'variable' => ['self::assertSame(1, $total);'];
        yield 'variable dans un tableau' => ['self::assertSame([1, 2], [1, $total]);'];
        yield 'variable dans un tableau imbriqué' => ['self::assertSame([[1]], [[$total]]);'];
        yield 'tableau déplié' => ['self::assertSame([1], [...$totals]);'];
        yield 'arguments dépliés' => ['self::assertSame(...$values);'];
        yield 'constante de classe' => ['self::assertSame(1, Order::DEFAULT_QUANTITY);'];
        yield 'type d\'un objet reçu' => ['$order = $factory->create(); self::assertInstanceOf(Order::class, $order);'];
        yield 'assertion d\'une autre classe' => ['Other::assertTrue(true);'];
    }

    #[DataProvider('provideAccompaniedTrivialAssertions')]
    #[Test]
    public function testUneAssertionTrivialeAccompagneeDUneVerificationEstSeulementSuperflue(string $check, string $rule): void
    {
        self::assertSame([$rule], $this->rules(self::testCode($check . ' self::assertTrue(true);')));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAccompaniedTrivialAssertions(): iterable
    {
        yield 'vraie assertion' => ['self::assertSame(1, $total);', QualityViolation::TRIVIAL_ASSERTION];
        yield 'exception attendue' => ['$this->expectException(\LogicException::class);', QualityViolation::TRIVIAL_ASSERTION];
        yield 'attente sur un mock' => ['$mock->expects(self::once())->method(\'run\');', QualityViolation::TRIVIAL_ASSERTION];
        yield 'expects(any()) ne vérifie rien' => ['$mock->expects(self::any())->method(\'run\');', QualityViolation::TRIVIAL_ONLY];
    }

    #[DataProvider('provideReflections')]
    #[Test]
    public function testLAppelDUneMethodePriveeParReflectionEstSignale(string $reflection, bool $reported): void
    {
        $violations = $this->analyzer()->analyze(self::testCode($reflection . ' self::assertSame(1, $total);'))->violations;

        self::assertCount($reported ? 1 : 0, $violations);
        if ($reported) {
            self::assertSame(QualityViolation::PRIVATE_CALL, $violations[0]->rule);
            self::assertStringContainsString('OrderWorkflow::validate()', $violations[0]->message);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideReflections(): iterable
    {
        yield 'getMethod()' => ['$method = $reflection->getMethod(\'validate\');', true];
        yield 'ReflectionMethod(objet, nom)' => ['$method = new \ReflectionMethod($sut, \'validate\');', true];
        yield 'ReflectionMethod(Classe::nom)' => ['$method = new \ReflectionMethod(\'OrderWorkflow::validate\');', true];
        yield 'méthode publique' => ['$method = $reflection->getMethod(\'submit\');', false];
    }

    #[Test]
    public function testUneClasseSansTestEstSignalee(): void
    {
        $analysis = $this->analyzer()->analyze(str_replace('testRun', 'helper', self::testCode('self::assertSame(1, $total);')));

        self::assertSame(0, $analysis->testCount);
        self::assertSame(QualityViolation::NO_TESTS, $analysis->violations[0]->rule);
    }

    #[Test]
    public function testUnTestDejaPresentDansLeFichierDOrigineNEstPasJuge(): void
    {
        // ÉTANT DONNÉ un test trivial qui existait déjà
        $code = self::testCode('self::assertTrue(true);');

        // ALORS il n'est signalé que s'il est nouveau
        self::assertSame([], $this->rules($code, baseline: $code));
        self::assertSame([QualityViolation::TRIVIAL_ONLY], $this->rules($code, baseline: str_replace('testRun', 'testOther', $code)));
    }

    #[Test]
    public function testUnCommentaireLibreEstSignaleAvecSaMethode(): void
    {
        $violations = $this->analyzer()->analyze(self::testCode("// calcul\n        self::assertSame(1, \$total);"))->violations;

        self::assertCount(1, $violations);
        self::assertSame(QualityViolation::FORBIDDEN_COMMENT, $violations[0]->rule);
        self::assertSame('testRun', $violations[0]->test);
    }

    #[Test]
    public function testUnCodeInvalideNEstPasJuge(): void
    {
        self::assertSame([], $this->rules('<?php final class {'));
    }

    /**
     * @return list<string>
     */
    private function rules(string $code, ?string $baseline = null): array
    {
        return array_map(
            static fn (QualityViolation $v): string => $v->rule,
            $this->analyzer()->analyze($code, $baseline)->violations,
        );
    }

    private function analyzer(): TestQualityAnalyzer
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        return new TestQualityAnalyzer($parser, new CoveredClassReader(), new CommentPolicy($parser));
    }

    private static function testCode(string $body): string
    {
        $sut = OrderWorkflow::class;

        return <<<PHP
            <?php

            namespace App\Tests\Dynamic;

            #[CoversClass(\\$sut::class)]
            final class SampleDynamicTest extends TestCase
            {
                public function testRun(): void
                {
                    $body
                }
            }
            PHP;
    }
}
