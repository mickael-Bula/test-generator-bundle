<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\Functional;

use Mika\TestGeneratorBundle\Functional\Dto\ScanResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ScanResult::class)]
final class ScanResultTest extends TestCase
{
    #[DataProvider('provideUrls')]
    #[Test]
    public function testPathRetireLesParametresDeLUrl(string $url, string $expected): void
    {
        self::assertSame($expected, (new ScanResult($url, null, [], [], ''))->path());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideUrls(): iterable
    {
        yield 'chemin simple' => ['/positions', '/positions'];
        yield 'chemin avec paramètres' => ['/positions?page=2', '/positions'];
        yield 'url vide' => ['', '/'];
        yield 'point d’interrogation seul' => ['?', '/'];
    }
}
