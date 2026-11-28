<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Feature\Clients;

use GuzzleHttp\Psr7\Response;
use RLeroi\Debrid\Clients\DebridLinkClient;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\TorrentNotFoundException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;

final class DebridLinkClientTest extends ClientTestCase
{
    private const API = 'https://debrid-link.com/api/v2/';

    public function testGetCachedFilesListsTheFilesOfADownloadedTorrent(): void
    {
        $client = $this->client(self::listing([self::torrent()]));

        $files = $client->getCachedFiles(self::MAGNET);

        $this->assertSame(['Example/Episode 1.mkv', 'Example/Episode 2.mkv'], array_column($files, 'path'));
        $this->assertSame(2000, $files[1]->size);

        $list = $this->assertRequest(0, 'GET', self::API . 'seedbox/list');
        $this->assertSame('Bearer ' . self::TOKEN, $list->getHeaderLine('Authorization'));
        $this->assertSame(['page' => '0', 'perPage' => '100'], self::query($list));
    }

    public function testFindsTheTorrentOnALaterPage(): void
    {
        $other = ['id' => 'x', 'hashString' => str_repeat('0', 40), 'downloadPercent' => 100, 'files' => []];
        $client = $this->client(self::listing([$other], pages: 2), self::listing([self::torrent()], pages: 2));

        $this->assertCount(2, $client->getCachedFiles(self::MAGNET));
        $this->assertSame('1', self::query($this->requests[1])['page']);
    }

    public function testGetCachedFilesIsEmptyWhenTheTorrentIsNotAdded(): void
    {
        $client = $this->client(self::listing([]));

        $this->assertSame([], $client->getCachedFiles(self::MAGNET));
        $this->assertCount(1, $this->requests);
    }

    public function testGetCachedFilesIsEmptyWhileTheTorrentIsDownloading(): void
    {
        $client = $this->client(self::listing([self::torrent(42)]));

        $this->assertSame([], $client->getCachedFiles(self::MAGNET));
    }

    public function testGetLinkReturnsTheDownloadUrlOfTheFile(): void
    {
        $client = $this->client(self::listing([self::torrent()]));

        $this->assertSame('https://debrid-link.com/dl/2', $client->getLink(self::MAGNET, 'Example/Episode 2.mkv'));
        $this->assertCount(1, $this->requests);
    }

    public function testGetLinkRequiresTheTorrentToBeAdded(): void
    {
        $client = $this->client(self::listing([]));

        $this->expectException(TorrentNotFoundException::class);

        $client->getLink(self::MAGNET, 'Example/Episode 1.mkv');
    }

    public function testGetLinkRequiresTheTorrentToBeDownloaded(): void
    {
        $client = $this->client(self::listing([self::torrent(42)]));

        $this->expectException(TorrentNotReadyException::class);
        $this->expectExceptionMessage('Downloaded: 42%');

        $client->getLink(self::MAGNET, 'Example/Episode 1.mkv');
    }

    public function testGetLinkFailsWhenTheFileHasNoDownloadUrl(): void
    {
        $torrent = self::torrent();
        $torrent['files'] = [['id' => 'f1', 'name' => 'Example/Episode 1.mkv', 'size' => 1000]];
        $client = $this->client(self::listing([$torrent]));

        $this->expectException(DebridException::class);
        $this->expectExceptionMessage('No download link available');

        $client->getLink(self::MAGNET, 'Example/Episode 1.mkv');
    }

    public function testAddMagnetAddsTheTorrentToTheSeedbox(): void
    {
        $client = $this->client(
            self::listing([]),
            self::json(['success' => true, 'value' => ['id' => 'new1', 'hashString' => self::HASH]]),
        );

        $this->assertSame('new1', $client->addMagnet(self::MAGNET));

        $add = $this->assertRequest(1, 'POST', self::API . 'seedbox/add');
        $this->assertSame(['url' => self::MAGNET, 'async' => 'true'], self::form($add));
    }

    public function testAddMagnetReturnsTheExistingTorrent(): void
    {
        $client = $this->client(self::listing([self::torrent(10)]));

        $this->assertSame('abc', $client->addMagnet(self::MAGNET));
        $this->assertCount(1, $this->requests);
    }

    public function testBadTokenBecomesAnAuthenticationException(): void
    {
        $client = $this->client(self::json(['success' => false, 'error' => 'badToken'], 401));

        try {
            $client->getCachedFiles(self::MAGNET);
            $this->fail('Expected an AuthenticationException');
        } catch (AuthenticationException $exception) {
            $this->assertSame('badToken', $exception->getErrorCode());
        }
    }

    public function testApiErrorsCarryTheirDescription(): void
    {
        $client = $this->client(
            self::listing([]),
            self::json(['success' => false, 'error' => 'maxTorrent', 'error_description' => 'Too many torrents'], 400),
        );

        try {
            $client->addMagnet(self::MAGNET);
            $this->fail('Expected a DebridException');
        } catch (DebridException $exception) {
            $this->assertSame('Too many torrents', $exception->getMessage());
            $this->assertSame('maxTorrent', $exception->getErrorCode());
        }
    }

    private function client(Response ...$responses): DebridLinkClient
    {
        return new DebridLinkClient(self::TOKEN, $this->http(...$responses), $this->sleeper());
    }

    /**
     * @param list<array<string, mixed>> $torrents
     */
    private static function listing(array $torrents, int $pages = 1): Response
    {
        return self::json([
            'success' => true,
            'value' => $torrents,
            'pagination' => ['page' => 0, 'pages' => $pages, 'next' => -1, 'previous' => -1],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function torrent(int $downloadPercent = 100): array
    {
        return [
            'id' => 'abc',
            'name' => 'Example',
            'hashString' => strtoupper(self::HASH),
            'downloadPercent' => $downloadPercent,
            'files' => [
                [
                    'id' => 'f1',
                    'name' => 'Example/Episode 1.mkv',
                    'size' => 1000,
                    'downloadUrl' => 'https://debrid-link.com/dl/1',
                    'downloadPercent' => $downloadPercent,
                ],
                [
                    'id' => 'f2',
                    'name' => 'Example/Episode 2.mkv',
                    'size' => 2000,
                    'downloadUrl' => 'https://debrid-link.com/dl/2',
                    'downloadPercent' => $downloadPercent,
                ],
            ],
        ];
    }
}
