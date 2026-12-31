<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Interceptor\Support;

/**
 * Applique des remplacements à un code source, de la fin vers le début : les positions restent valides.
 */
final class SourceEdits
{
    /**
     * @param array<int, array{0: int, 1: string}> $edits position de début => [position de fin incluse, remplacement]
     *
     * @return string|null null s'il n'y a rien à remplacer
     */
    public static function replace(string $code, array $edits): ?string
    {
        $spans = [];
        foreach ($edits as $start => [$end, $text]) {
            $spans[] = [$start, $end - $start + 1, $text];
        }

        return self::splice($code, $spans);
    }

    /**
     * @param list<array{0: int, 1: int, 2: string}> $edits [position, longueur remplacée (0 : insertion), texte]
     *
     * @return string|null null s'il n'y a rien à remplacer
     */
    public static function splice(string $code, array $edits): ?string
    {
        if ([] === $edits) {
            return null;
        }

        usort($edits, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($edits as [$position, $length, $text]) {
            $code = substr_replace($code, $text, $position, $length);
        }

        return $code;
    }
}
