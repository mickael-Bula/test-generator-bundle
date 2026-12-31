<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Util;

use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;

final class UnifiedDiff
{
    public static function between(string $before, string $after, string $beforeLabel = 'avant', string $afterLabel = 'après'): string
    {
        return (new Differ(new UnifiedDiffOutputBuilder("--- $beforeLabel\n+++ $afterLabel\n")))->diff($before, $after);
    }
}
