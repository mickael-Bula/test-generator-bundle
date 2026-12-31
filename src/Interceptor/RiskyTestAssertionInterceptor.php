<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Interceptor;

use Mika\TestGeneratorBundle\Extractor\MethodSource;
use Mika\TestGeneratorBundle\Interceptor\Support\CallArgumentLocator;
use Mika\TestGeneratorBundle\Interceptor\Support\PhpUnitFailureLocator;
use Mika\TestGeneratorBundle\Interceptor\Support\SutPropertyFinder;
use Mika\TestGeneratorBundle\Interceptor\Support\SutReceiver;
use Mika\TestGeneratorBundle\Reflection\ResolvedAst;
use Mika\TestGeneratorBundle\Reflection\ReturnedStateAnalyzer;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\PrettyPrinter\Standard;
use Psr\Cache\InvalidArgumentException;

/** @noinspection PhpUnused */
final readonly class RiskyTestAssertionInterceptor implements ErrorInterceptorInterface
{
    private const NO_ASSERTION = '/^\d+\)\s+[\w\\\\]+::(?<test>\w+)[^\r\n]*\RThis test did not perform any assertions/m';

    public function __construct(
        private PhpUnitFailureLocator $locator,
        private Parser $parser,
        private SutPropertyFinder $sutProperty,
        private ReturnedStateAnalyzer $returned,
    ) {
    }

    public function supports(string $errorOutput): bool
    {
        return 1 === preg_match(self::NO_ASSERTION, $errorOutput);
    }

    /**
     * @throws \ReflectionException|InvalidArgumentException
     */
    public function intercept(string $errorOutput): string
    {
        preg_match_all(self::NO_ASSERTION, $errorOutput, $m);

        $located = $this->locator->locate($errorOutput);
        $stmts = $this->parse($located->testFile);
        $sut = null !== $located->sut && class_exists($located->sut) ? new \ReflectionClass($located->sut) : null;
        $property = null !== $sut ? $this->sutProperty->find($stmts, $sut->getName()) : null;

        $md = "### Tests sans aucune assertion (PHPUnit les déclare « risky »)\n";
        foreach (array_unique($m['test']) as $test) {
            $md .= sprintf("\n- `%s` : le test s'exécute mais ne vérifie rien.\n", $test);
            $md .= $this->advice($test, $stmts, $sut, $property);
        }

        return $md . "\nRègles :\n"
            . "- Ne supprime pas le test et n'ajoute ni `assertTrue(true)` ni `markTestSkipped()` : ajoute une vraie vérification.\n"
            . "- Une vérification = valeur retournée, état d'un objet modifié par le SUT (`assertSame(attendu, \$objet->getX())`) "
            . "ou appel de mock (`expects(self::exactly(n))` déclaré AVANT l'appel).\n"
            . "- Donne à chaque donnée d'entrée une valeur DISTINCTE : une inversion de champs dans le code serait alors détectée.\n";
    }

    /**
     * @param array<Node> $stmts statements déjà passés par NameResolver
     * @param \ReflectionClass<object>|null $sut
     *
     * @throws \ReflectionException
     */
    private function advice(string $test, array $stmts, ?\ReflectionClass $sut, ?string $property): string
    {
        $fallback = "  - Ajoute au moins une vérification sur le résultat ou l'état observable.\n";
        $finder = new NodeFinder();
        $method = $finder->findFirst($stmts, static fn (Node $n): bool => $n instanceof Node\Stmt\ClassMethod && $n->name->toString() === $test);
        if (!$method instanceof Node\Stmt\ClassMethod || null === $sut) {
            return $fallback;
        }
        $body = $method->stmts ?? [];

        $receiver = SutReceiver::in($body, $sut->getName(), $property);

        $md = '';
        foreach ($finder->findInstanceOf($body, Node\Expr\MethodCall::class) as $call) {
            $name = $call->name instanceof Node\Identifier ? $call->name->toString() : '';
            if ($receiver->is($call->var) && $sut->hasMethod($name) && $sut->getMethod($name)->isPublic()) {
                $md .= $this->describeCall($call, $sut->getMethod($name), $body);
            }
        }

        return '' !== $md ? $md : $fallback;
    }

    /**
     * @param array<Node\Stmt> $body
     *
     * @throws \ReflectionException
     */
    private function describeCall(Node\Expr\MethodCall $call, \ReflectionMethod $m, array $body): string
    {
        $printer = new Standard();
        $signature = sprintf(
            '%s(%s)%s',
            $m->getName(),
            implode(
                ', ',
                array_map(static fn (\ReflectionParameter $p): string => trim(($p->getType() ?? '') . ' $' . $p->getName()), $m->getParameters())
            ),
            $m->hasReturnType() ? ': ' . $m->getReturnType() : '',
        );
        $md = sprintf("  - Il appelle `%s`.\n", $signature);

        $type = $m->getReturnType();
        if (null === $type || \in_array((string) $type, ['void', 'never'], true)) {
            return $md . "  - La méthode ne retourne rien : vérifie son EFFET (état d'un argument qu'elle modifie, ou appel de mock "
                . "`expects(self::exactly(n))` déclaré AVANT l'appel).\n" . $this->code($m);
        }

        // Variable qui reçoit le résultat, sinon `$result`
        $var = 'result';
        foreach ((new NodeFinder())->findInstanceOf($body, Node\Expr\Assign::class) as $assign) {
            if ($assign->expr === $call && $assign->var instanceof Node\Expr\Variable && \is_string($assign->var->name)) {
                $var = $assign->var->name;
                $captured = true;
            }
        }
        $md .= isset($captured)
            ? sprintf("  - Le résultat est dans `\$%s`.\n", $var)
            : sprintf("  - Récupère le résultat : `\$%s = %s;`\n", $var, $printer->prettyPrintExpr($call));

        $entries = $this->returned->describe($m, $this->arguments($call, $m, $printer));
        if ([] !== $entries) {
            $md .= "  - Assertions candidates, déduites de ce que le code affecte à l'objet retourné (à relire, et à compléter par les cas limites) :\n";
            foreach ($entries as $e) {
                $md .= '      ' . $this->assertion($e, $var) . "\n";
            }

            return $md;
        }

        if ($type instanceof \ReflectionNamedType && !$type->isBuiltin() && class_exists($type->getName())) {
            $getters = [];
            foreach ((new \ReflectionClass($type->getName()))->getMethods(\ReflectionMethod::IS_PUBLIC) as $g) {
                if (1 === preg_match('/^(get|is|has)[A-Z]/', $g->getName()) && 0 === $g->getNumberOfRequiredParameters()) {
                    $getters[] = sprintf('`%s(): %s`', $g->getName(), $g->hasReturnType() ? $g->getReturnType() : 'mixed');
                }
            }

            return $md . '  - Accesseurs de l\'objet retourné : ' . implode(', ', \array_slice($getters, 0, 15))
                . ". Vérifie ceux que la méthode produit.\n" . $this->code($m);
        }

        return $md . "  - Compare `\$$var` à une EXPRESSION des données d'entrée (la formule du code ci-dessous), "
            . "jamais à un résultat calculé de tête.\n"
            . $this->code($m);
    }

    /**
     * @return array<string, string> paramètre de la méthode => expression passée par le test
     */
    private function arguments(Node\Expr\MethodCall $call, \ReflectionMethod $method, Standard $printer): array
    {
        return array_map($printer->prettyPrintExpr(...), CallArgumentLocator::byParameter($call, $method));
    }

    /**
     * @param array{getter: string, expression: string, volatile: bool} $e
     */
    private function assertion(array $e, string $var): string
    {
        $actual = sprintf('$%s->%s()', $var, $e['getter']);
        $expression = $e['expression'];

        return match (true) {
            $e['volatile'] => 1 === preg_match('/new\s+(\\\\?[\w\\\\]+)/', $expression, $c)
                ? sprintf('self::assertInstanceOf(\\%s::class, %s);   // valeur non déterministe : on vérifie le type', ltrim($c[1], '\\'), $actual)
                : sprintf('self::assertNotNull(%s);   // valeur non déterministe', $actual),
            'true' === strtolower($expression) => sprintf('self::assertTrue(%s);', $actual),
            'false' === strtolower($expression) => sprintf('self::assertFalse(%s);', $actual),
            'null' === strtolower($expression) => sprintf('self::assertNull(%s);', $actual),
            default => sprintf('self::assertSame(%s, %s);', $expression, $actual),
        };
    }

    private function code(\ReflectionMethod $m): string
    {
        $code = MethodSource::full($m);

        return null === $code
            ? "  - Code de la méthode trop long : lis sa signature et déduis la logique.\n"
            : sprintf(
                "  - Code réel de `%s::%s()` :\n%s\n",
                $m->getDeclaringClass()->getShortName(),
                $m->getName(),
                MethodSource::fenced($code, '    ')
            );
    }

    /**
     * @return array<Node> statements passés par NameResolver
     */
    private function parse(?string $file): array
    {
        if (null === $file || !is_file($file)) {
            return [];
        }

        return ResolvedAst::parse($this->parser, (string) file_get_contents($file)) ?? [];
    }
}
