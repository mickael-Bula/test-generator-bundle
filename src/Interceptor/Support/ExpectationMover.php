<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Interceptor\Support;

use PhpParser\Node;

/**
 * Remonte des attentes de mock avant une instruction d'ancrage, commentaires de l'ancre compris (marqueur « QUAND »).
 */
final class ExpectationMover
{
    /**
     * @param iterable<array{0: Node\Stmt, 1: Node\Stmt}> $moves [attente à déplacer, instruction d'ancrage]
     *
     * @return string|null null si rien n'a été déplacé
     */
    public static function move(string $testCode, iterable $moves): ?string
    {
        $edits = []; // [position, longueur, texte]
        $inserts = [];
        $eol = str_contains($testCode, "\r\n") ? "\r\n" : "\n";

        foreach ($moves as [$expectation, $anchor]) {
            $start = $expectation->getStartFilePos();
            $end = $expectation->getEndFilePos();

            // Insertion avant le premier commentaire de l'ancre, à l'indentation de la ligne
            $position = $anchor->getStartFilePos();
            foreach ($anchor->getComments() as $comment) {
                $position = min($position, $comment->getStartFilePos());
            }
            $newline = strrpos(substr($testCode, 0, $position), "\n");
            $lineStart = false === $newline ? 0 : $newline + 1;
            $indent = substr($testCode, $lineStart, $position - $lineStart);
            if ('' !== trim($indent)) {
                continue; // du code précède l'ancre sur sa ligne : on ne touche pas
            }

            $inserts[$lineStart] = ($inserts[$lineStart] ?? '') . $indent . substr($testCode, $start, $end - $start + 1) . $eol . $eol;
            [$from, $length] = SourceSpan::lines($testCode, $start, $end);
            $edits[] = [$from, $length, ''];
        }
        foreach ($inserts as $position => $text) {
            $edits[] = [$position, 0, $text];
        }

        return SourceEdits::splice($testCode, $edits);
    }
}
