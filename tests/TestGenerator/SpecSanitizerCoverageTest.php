<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Tests\TestGenerator;

use Mika\TestGeneratorBundle\Reflection\ThrownMessages;
use Mika\TestGeneratorBundle\Spec\SpecExpectationChecker;
use Mika\TestGeneratorBundle\Spec\SpecSanitizer;
use Mika\TestGeneratorBundle\Tests\Reflection\Fixture\OrderWorkflow;
use Mika\TestGeneratorBundle\Tests\TestGenerator\Fixture\FinalDependency;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SpecSanitizer::class)]
final class SpecSanitizerCoverageTest extends TestCase
{
    private const SPEC = <<<'MD'
# Spécification des Tests

---

## Méthode `cancel()`

### Cas de tests

#### `testCancel`
* **Type** : `NORMAL`

---

## Méthode `save()`

### Cas de tests

#### `testSave`
* **Type** : `NORMAL`
MD;

    #[Test]
    public function testLaSectionDUneMethodePriveeEstRemplaceeParUneNoteDeCouverture(): void
    {
        // QUAND la spec contient une section pour une méthode privée
        $result = $this->sanitizer()->sanitize(self::SPEC, OrderWorkflow::class);

        // ALORS la section disparaît, et la note dit par quelles méthodes publiques passer
        self::assertStringContainsString('## Méthode `cancel()`', $result);
        self::assertStringNotContainsString('## Méthode `save()`', $result);
        self::assertStringContainsString("- `submit()` exerce aussi : `save()`, `validate()`, `check()`\n", $result);
        self::assertStringContainsString("- `cancel()` exerce aussi : `save()`\n", $result);
        self::assertStringNotContainsString('- `retry()`', $result);
        self::assertStringNotContainsString('- `call()`', $result);
    }

    #[Test]
    public function testUnSecondPassageNeDoublePasLaNote(): void
    {
        $once = $this->sanitizer()->sanitize(self::SPEC, OrderWorkflow::class);

        self::assertSame($once, $this->sanitizer()->sanitize($once, OrderWorkflow::class));
        self::assertSame(1, substr_count($once, '## Méthodes non publiques'));
    }

    #[Test]
    public function testSansMethodePriveeAucuneNoteNEstAjoutee(): void
    {
        self::assertStringNotContainsString(
            '## Méthodes non publiques',
            $this->sanitizer()->sanitize('# Spécification des Tests', FinalDependency::class),
        );
    }

    private function sanitizer(): SpecSanitizer
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        return new SpecSanitizer($parser, new SpecExpectationChecker(new ThrownMessages($parser)));
    }
}
