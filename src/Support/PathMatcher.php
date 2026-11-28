<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Support;

use RLeroi\Debrid\Dtos\DebridFileDto;

/**
 * Finds a file in a listing by path.
 *
 * @internal
 */
final class PathMatcher
{
    /**
     * Canonical form used for comparing paths: no leading slashes, no
     * surrounding whitespace and no repeated whitespace.
     */
    public static function normalize(string $path): string
    {
        return ltrim(trim((string) preg_replace('/\s{2,}/', ' ', $path)), '/');
    }

    /**
     * Exact (normalised) match first. Otherwise a single file whose path only
     * differs by leading folders, so a path keeps working when one provider
     * includes the torrent's root folder and another does not.
     *
     * @param iterable<DebridFileDto> $files
     */
    public static function find(iterable $files, string $path): ?DebridFileDto
    {
        $needle = self::normalize($path);
        if ($needle === '') {
            return null;
        }

        $loose = [];
        foreach ($files as $file) {
            $candidate = self::normalize($file->path);
            if ($candidate === $needle) {
                return $file;
            }

            if (
                $candidate !== ''
                && (str_ends_with($candidate, '/' . $needle) || str_ends_with($needle, '/' . $candidate))
            ) {
                $loose[] = $file;
            }
        }

        return count($loose) === 1 ? $loose[0] : null;
    }
}
