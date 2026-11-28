<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Support\PathMatcher;

final class PathMatcherTest extends TestCase
{
    public function testNormalizeStripsLeadingSlashesAndRepeatedWhitespace(): void
    {
        $this->assertSame('Show/Episode 1.mkv', PathMatcher::normalize(' //Show/Episode   1.mkv '));
    }

    public function testFindsAnExactMatch(): void
    {
        $files = self::files('Show/Episode 1.mkv', 'Show/Episode 2.mkv');

        $this->assertSame($files[1], PathMatcher::find($files, '/Show/Episode  2.mkv'));
    }

    public function testPrefersTheExactMatchOverALooseOne(): void
    {
        $files = self::files('Extras/Episode 1.mkv', 'Episode 1.mkv');

        $this->assertSame($files[1], PathMatcher::find($files, 'Episode 1.mkv'));
    }

    public function testFindsAFileListedWithAnExtraRootFolder(): void
    {
        $files = self::files('Show/Season 1/Episode 1.mkv', 'Show/Season 1/Episode 2.mkv');

        $this->assertSame($files[0], PathMatcher::find($files, 'Season 1/Episode 1.mkv'));
    }

    public function testFindsAFileRequestedWithAnExtraRootFolder(): void
    {
        $files = self::files('Season 1/Episode 1.mkv', 'Season 1/Episode 2.mkv');

        $this->assertSame($files[1], PathMatcher::find($files, 'Show/Season 1/Episode 2.mkv'));
    }

    public function testDoesNotGuessBetweenSeveralLooseMatches(): void
    {
        $files = self::files('Season 1/Episode 1.mkv', 'Season 2/Episode 1.mkv');

        $this->assertNull(PathMatcher::find($files, 'Episode 1.mkv'));
    }

    public function testDoesNotMatchPartialNames(): void
    {
        $files = self::files('Show/My Episode 1.mkv');

        $this->assertNull(PathMatcher::find($files, 'Episode 1.mkv'));
        $this->assertNull(PathMatcher::find($files, ''));
    }

    /**
     * @return list<DebridFileDto>
     */
    private static function files(string ...$paths): array
    {
        return array_map(
            static fn (string $path): DebridFileDto => new DebridFileDto($path, 1, []),
            array_values($paths),
        );
    }
}
