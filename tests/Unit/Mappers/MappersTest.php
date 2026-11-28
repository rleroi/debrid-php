<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Unit\Mappers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RLeroi\Debrid\Mappers\AllDebridMapper;
use RLeroi\Debrid\Mappers\DebridLinkMapper;
use RLeroi\Debrid\Mappers\EasyDebridMapper;
use RLeroi\Debrid\Mappers\PremiumizeMapper;
use RLeroi\Debrid\Mappers\RealDebridMapper;
use RLeroi\Debrid\Mappers\TorBoxMapper;

final class MappersTest extends TestCase
{
    private const TORBOX_FILES = [
        ['id' => 0, 'name' => 'Show/Episode  1.mkv ', 'size' => 10],
        ['id' => 1, 'name' => 'Show/Episode 2.mkv', 'size' => '20'],
    ];

    /**
     * @return array<string, array{array<array-key, mixed>}>
     */
    public static function torBoxResponses(): array
    {
        $torrent = ['hash' => 'abc', 'name' => 'Show', 'files' => self::TORBOX_FILES, 'tags' => ['a']];

        return [
            'checkcached as list' => [['data' => [$torrent]]],
            'checkcached as object' => [['data' => ['abc' => $torrent]]],
            'mylist with an id' => [['data' => $torrent]],
        ];
    }

    /**
     * @param array<array-key, mixed> $response
     */
    #[DataProvider('torBoxResponses')]
    public function testTorBoxMapsEveryResponseShape(array $response): void
    {
        $files = (new TorBoxMapper())->mapFiles($response);

        $this->assertSame(['Show/Episode 1.mkv', 'Show/Episode 2.mkv'], array_column($files, 'path'));
        $this->assertSame([10, 20], array_column($files, 'size'));
        $this->assertSame(1, $files[1]->data['id']);
    }

    /**
     * @return array<string, array{array<array-key, mixed>}>
     */
    public static function emptyTorBoxResponses(): array
    {
        return [
            'no data' => [['success' => true, 'data' => null]],
            'empty list' => [['data' => []]],
            'torrent without files yet' => [['data' => ['hash' => 'abc', 'files' => null, 'tags' => ['a']]]],
            'torrent with an empty file list' => [['data' => [['hash' => 'abc', 'files' => []]]]],
        ];
    }

    /**
     * @param array<array-key, mixed> $response
     */
    #[DataProvider('emptyTorBoxResponses')]
    public function testTorBoxMapsMissingFilesToNothing(array $response): void
    {
        $this->assertSame([], (new TorBoxMapper())->mapFiles($response));
    }

    public function testRealDebridMapsSelectedFilesWithTheirLinks(): void
    {
        $files = (new RealDebridMapper())->mapFiles([
            'files' => [
                ['id' => 1, 'path' => '/a.mkv', 'bytes' => 1, 'selected' => 0],
                ['id' => 2, 'path' => '/dir/b.mkv', 'bytes' => 2, 'selected' => 1],
            ],
            'links' => ['https://real-debrid.com/d/B'],
        ]);

        $this->assertCount(1, $files);
        $this->assertSame('dir/b.mkv', $files[0]->path);
        $this->assertSame(2, $files[0]->size);
        $this->assertSame('https://real-debrid.com/d/B', $files[0]->data['link']);
    }

    public function testRealDebridLeavesOutLinksThatDoNotLineUp(): void
    {
        $files = (new RealDebridMapper())->mapFiles([
            'files' => [
                ['id' => 1, 'path' => '/a.mkv', 'bytes' => 1, 'selected' => 1],
                ['id' => 2, 'path' => '/b.mkv', 'bytes' => 2, 'selected' => 1],
            ],
            'links' => ['https://real-debrid.com/d/ARCHIVE'],
        ]);

        $this->assertCount(2, $files);
        $this->assertArrayNotHasKey('link', $files[0]->data);
    }

    public function testAllDebridLeavesOutTheTorrentsOwnFolder(): void
    {
        $tree = [['n' => 'Show', 'e' => [
            ['n' => 'a.mkv', 's' => 1, 'l' => 'https://alldebrid.com/f/a'],
            ['n' => 'Subs', 'e' => [['n' => 'a.srt', 's' => 2, 'l' => 'https://alldebrid.com/f/s']]],
        ]]];

        $fromFiles = (new AllDebridMapper())->mapFiles(['data' => ['magnets' => [['id' => '1', 'files' => $tree]]]]);
        $fromStatus = (new AllDebridMapper())->mapFiles(['data' => ['magnets' => ['id' => 1, 'files' => $tree]]]);

        $this->assertSame(['a.mkv', 'Subs/a.srt'], array_column($fromFiles, 'path'));
        $this->assertEquals($fromFiles, $fromStatus);
    }

    public function testAllDebridMapsASingleFileAtTheRoot(): void
    {
        $files = (new AllDebridMapper())->mapFiles(['data' => ['magnets' => [['id' => '1', 'files' => [
            ['n' => 'movie.mkv', 's' => 5, 'l' => 'https://alldebrid.com/f/m'],
        ]]]]]);

        $this->assertSame(['movie.mkv'], array_column($files, 'path'));
        $this->assertSame([], (new AllDebridMapper())->mapFiles(['data' => ['magnets' => []]]));
    }

    public function testPremiumizeOnlyMapsSuccessfulResponses(): void
    {
        $content = [['path' => 'Show/Season 1/a.mkv', 'size' => 1], ['path' => 'single.mkv', 'size' => 2]];

        $files = (new PremiumizeMapper())->mapFiles(['status' => 'success', 'content' => $content]);

        $this->assertSame(['Season 1/a.mkv', 'single.mkv'], array_column($files, 'path'));
        $this->assertSame([], (new PremiumizeMapper())->mapFiles(['status' => 'error', 'content' => $content]));
        $this->assertSame([], (new PremiumizeMapper())->mapFiles(['status' => 'success']));
    }

    public function testDebridLinkMapsTheFilesOfATorrent(): void
    {
        $files = (new DebridLinkMapper())->mapFiles(['id' => 't', 'files' => [
            ['id' => 'f', 'name' => 'Show/a.mkv', 'size' => 3, 'downloadUrl' => 'https://debrid-link.com/dl/a'],
        ]]);

        $this->assertSame('Show/a.mkv', $files[0]->path);
        $this->assertSame(3, $files[0]->size);
    }

    public function testEasyDebridBuildsThePathFromFolderOrDirectory(): void
    {
        $looked = (new EasyDebridMapper())->mapFiles(['result' => [['cached' => true, 'files' => [
            ['name' => 'a.mkv', 'folder' => 'Show/Season 1', 'size' => 1],
            ['name' => 'single.mkv', 'folder' => '', 'size' => 2],
        ]]]]);
        $generated = (new EasyDebridMapper())->mapFiles(['files' => [
            ['filename' => 'a.mkv', 'directory' => ['Show', 'Season 1'], 'size' => 1, 'url' => 'https://cdn/a'],
            ['filename' => 'single.mkv', 'directory' => [], 'size' => 2, 'url' => 'https://cdn/s'],
        ]]);

        $this->assertSame(['Show/Season 1/a.mkv', 'single.mkv'], array_column($looked, 'path'));
        $this->assertSame(array_column($looked, 'path'), array_column($generated, 'path'));
    }
}
