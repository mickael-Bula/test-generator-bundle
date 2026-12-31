<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Interceptor;

use Mika\TestGeneratorBundle\Interceptor\RiskyTestAssertionInterceptor;
use Mika\TestGeneratorBundle\Interceptor\Support\SutPropertyFinder;
use Mika\TestGeneratorBundle\Reflection\ReturnedStateAnalyzer;
use Mika\TestGeneratorBundle\Tests\Interceptor\Fixture\FailureLocation;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RiskyTestAssertionInterceptor::class)]
final class RiskyTestAssertionInterceptorTest extends TestCase
{
    private FailureLocation $location;

    protected function setUp(): void
    {
        $this->location = new FailureLocation();
    }

    protected function tearDown(): void
    {
        $this->location->remove();
    }

    #[DataProvider('provideCalls')]
    #[Test]
    public function testProposeUneAssertionDeduiteDeLAppel(string $statements, string $expected): void
    {
        self::assertStringContainsString($expected, $this->intercept($statements));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideCalls(): iterable
    {
        $assertion = "self::assertSame('Ada', \$%s->getLabel());";
        yield 'propriété du test' => ["\$badge = \$this->service->badge('Ada');", sprintf($assertion, 'badge')];
        yield 'argument nommé' => ["\$badge = \$this->service->badge(text: 'Ada');", sprintf($assertion, 'badge')];
        yield 'variable locale, résultat ignoré' => ["\$local = new GreetingService(\$names);\n\$local->badge('Ada');", sprintf($assertion, 'result')];
    }

    #[Test]
    public function testUnAppelSurUnAutreObjetNeDonneQueLeConseilGeneral(): void
    {
        $hint = $this->intercept("\$other->badge('Ada');");

        self::assertStringContainsString("Ajoute au moins une vérification sur le résultat ou l'état observable.", $hint);
        self::assertStringNotContainsString('Il appelle', $hint);
    }

    private function intercept(string $statements): string
    {
        $this->location->write(<<<PHP
            <?php
            namespace App\Tests\Dynamic;
            use Mika\TestGeneratorBundle\Tests\Interceptor\Fixture\GreetingService;
            #[CoversClass(GreetingService::class)]
            final class SampleDynamicTest extends TestCase
            {
                private GreetingService \$service;
                public function testBadge(): void
                {
                    $statements
                }
            }
            PHP);
        $report = "1) App\\Tests\\Dynamic\\SampleDynamicTest::testBadge\nThis test did not perform any assertions\n\n" . $this->location->testFile . ":8\n";
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $interceptor = new RiskyTestAssertionInterceptor($this->location->locator(), $parser, new SutPropertyFinder(), new ReturnedStateAnalyzer($parser));
        self::assertTrue($interceptor->supports($report));

        return $interceptor->intercept($report);
    }
}
