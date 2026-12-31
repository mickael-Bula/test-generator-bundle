<?php

declare(strict_types=1);

namespace Mika\TestGeneratorBundle\Util;

/**
 * Tests en échec conservés par TestGenerator : « <date>_<Classe>_FailedTest.php ».
 * L'ancien suffixe « _FailedTestV2 » reste lu : les fichiers déjà enregistrés gardent leur nom.
 */
final class FailedTestFiles
{
    private const SUFFIXES = ['_FailedTest.php', '_FailedTestV2.php'];

    /**
     * @param string|null $shortClassName nom court de la classe testée, ou null pour toutes
     *
     * @return list<string> du plus ancien au plus récent (le nom commence par la date)
     */
    public static function find(string $dir, ?string $shortClassName = null): array
    {
        $prefix = rtrim($dir, '/\\') . (null === $shortClassName ? '/*' : '/*_' . $shortClassName);

        $files = [];
        foreach (self::SUFFIXES as $suffix) {
            $files = [...$files, ...(glob($prefix . $suffix) ?: [])];
        }
        sort($files);

        return $files;
    }
}
