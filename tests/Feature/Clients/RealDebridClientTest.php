<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Feature\Clients;

use GuzzleHttp\Psr7\Response;
use RLeroi\Debrid\Clients\RealDebridClient;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\FileNotFoundException;
use RLeroi\Debrid\Exceptions\RateLimitException;
use RLeroi\Debrid\Exceptions\TorrentNotFoundException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;

final class RealDebridClientTest extends ClientTestCase
{
    private const API = 'https://api.real-debrid.com/rest/1.0/';

    public function testGetCachedFilesListsTheSelectedFilesOfADownloadedTorrent(): void
    {
        $client = $this->client(self::listing('downloaded'), self::info());

        $files = $client->getCachedFiles(self::MAGNET);

        $this->assertSame(['Show/Episode 1.mkv', 'Show/Episode 3.mkv'], array_column($files, 'path'));
        $this->assertSame(1000, $files[0]->size);
        $this->assertSame('https://real-debrid.com/d/ONE', $files[0]->data['link']);
        $this->assertSame('https://real-debrid.com/d/THREE', $files[1]->data['link']);

        $list = $this->assertRequest(0, 'GET', self::API . 'torrents');
        $this->assertSame('Bearer ' . self::TOKEN, $list->getHeaderLine('Authorization'));
        $this->assertSame(['page' => '1', 'limit' => '1000'], self::query($list));
        $this->assertRequest(1, 'GET', self::API . 'torrents/info/RD1');
    }

    public function testGetCachedFilesIsEmptyWhenTheTorrentIsNotAdded(): void
    {
        $client = $this->client(new Response(204));

        $this->assertSame([], $client->getCachedFiles(self::MAGNET));
    }

    /**
     * Regression: an operator precedence bug made every status count as "downloaded".
     */
    public function testGetCachedFilesIsEmptyWhileTheTorrentIsDownloading(): void
    {
        $client = $this->client(self::listing('downloading'));

        $this->assertSame([], $client->getCachedFiles(self::MAGNET));
        $this->assertCount(1, $this->requests, 'The status from the list is enough');
    }

    public function testFindsTheTorrentOnALaterPage(): void
    {
        $other = ['id' => 'X', 'hash' => str_repeat('0', 40), 'status' => 'downloaded'];
        $client = $this->client(self::json(array_fill(0, 1000, $other)), self::listing('downloaded'), self::info());

        $this->assertCount(2, $client->getCachedFiles(self::MAGNET));
        $this->assertSame('2', self::query($this->requests[1])['page']);
    }

    public function testGetLinkUnrestrictsTheLinkOfTheRequestedFile(): void
    {
        $client = $this->client(
            self::listing('downloaded'),
            self::info(),
            self::json(['download' => 'https://cdn.real-debrid.com/episode-3.mkv']),
        );

        $link = $client->getLink(self::MAGNET, '/Show/Episode 3.mkv');

        $this->assertSame('https://cdn.real-debrid.com/episode-3.mkv', $link);
        $unrestrict = $this->assertRequest(2, 'POST', self::API . 'unrestrict/link');
        $this->assertSame(['link' => 'https://real-debrid.com/d/THREE'], self::form($unrestrict));
    }

    public function testGetLinkReusesTheListingOfGetCachedFiles(): void
    {
        $client = $this->client(
            self::listing('downloaded'),
            self::info(),
            self::json(['download' => 'https://cdn.real-debrid.com/episode-1.mkv']),
        );

        $files = $client->getCachedFiles(self::MAGNET);
        $client->getLink(self::MAGNET, $files[0]->path);

        $this->assertCount(3, $this->requests, 'list + info + unrestrict, without a second lookup');
    }

    public function testAFailedLinkDropsTheReusedListing(): void
    {
        $client = $this->client(
            self::listing('downloaded'),
            self::info(),
            self::json(['error' => 'unknown_ressource', 'error_code' => 7], 404),
            self::listing('downloaded'),
            self::info(),
            self::json(['download' => 'https://cdn.real-debrid.com/episode-1.mkv']),
        );

        try {
            $client->getLink(self::MAGNET, 'Show/Episode 1.mkv');
            $this->fail('Expected a DebridException');
        } catch (TorrentNotFoundException) {
        }

        $this->assertSame(
            'https://cdn.real-debrid.com/episode-1.mkv',
            $client->getLink(self::MAGNET, 'Show/Episode 1.mkv'),
        );
        $this->assertCount(6, $this->requests);
    }

    public function testGetLinkRequiresTheTorrentToBeAdded(): void
    {
        $client = $this->client(self::json([]));

        $this->expectException(TorrentNotFoundException::class);
        $this->expectExceptionMessage('Please add it first using addMagnet()');

        $client->getLink(self::MAGNET, 'Show/Episode 1.mkv');
    }

    public function testGetLinkRequiresTheTorrentToBeDownloaded(): void
    {
        $client = $this->client(self::listing('queued'));

        $this->expectException(TorrentNotReadyException::class);
        $this->expectExceptionMessage('Current status: queued');

        $client->getLink(self::MAGNET, 'Show/Episode 1.mkv');
    }

    public function testGetLinkRejectsAFileThatWasNotSelected(): void
    {
        $client = $this->client(self::listing('downloaded'), self::info());

        $this->expectException(FileNotFoundException::class);

        $client->getLink(self::MAGNET, 'Show/Episode 2.mkv');
    }

    public function testGetLinkFailsWhenTheLinksDoNotLineUpWithTheFiles(): void
    {
        $client = $this->client(self::listing('downloaded'), self::info(links: ['https://real-debrid.com/d/RAR']));

        $this->expectException(DebridException::class);
        $this->expectExceptionMessage('No download link available');

        $client->getLink(self::MAGNET, 'Show/Episode 1.mkv');
    }

    public function testAddMagnetAddsTheMagnetAndSelectsAllFilesOnceConverted(): void
    {
        $client = $this->client(
            new Response(204),
            self::json(['id' => 'NEW', 'uri' => 'https://api.real-debrid.com/rest/1.0/torrents/info/NEW'], 201),
            self::json(['error' => 'unknown_ressource', 'error_code' => 7], 404),
            self::json(['id' => 'NEW', 'status' => 'magnet_conversion']),
            self::json(['id' => 'NEW', 'status' => 'waiting_files_selection']),
            new Response(204),
        );

        $this->assertSame('NEW', $client->addMagnet(self::MAGNET));

        $add = $this->assertRequest(1, 'POST', self::API . 'torrents/addMagnet');
        $this->assertSame(['magnet' => self::MAGNET], self::form($add));
        $select = $this->assertRequest(5, 'POST', self::API . 'torrents/selectFiles/NEW');
        $this->assertSame(['files' => 'all'], self::form($select));
        $this->assertSame([500, 1000], $this->sleeps);
    }

    public function testAddMagnetReturnsTheExistingTorrent(): void
    {
        $client = $this->client(self::listing('downloaded'));

        $this->assertSame('RD1', $client->addMagnet(self::MAGNET));
        $this->assertCount(1, $this->requests);
    }

    public function testAddMagnetFinishesAPendingFileSelection(): void
    {
        $client = $this->client(
            self::listing('waiting_files_selection'),
            self::json(['id' => 'RD1', 'status' => 'waiting_files_selection']),
            new Response(204),
        );

        $this->assertSame('RD1', $client->addMagnet(self::MAGNET));
        $this->assertRequest(2, 'POST', self::API . 'torrents/selectFiles/RD1');
    }

    public function testAddMagnetAddsAgainWhenTheExistingTorrentFailed(): void
    {
        $client = $this->client(
            self::listing('magnet_error'),
            self::json(['id' => 'NEW'], 201),
            self::json(['id' => 'NEW', 'status' => 'downloaded']),
        );

        $this->assertSame('NEW', $client->addMagnet(self::MAGNET));
        $this->assertCount(3, $this->requests, 'Nothing to select for an already downloaded torrent');
    }

    public function testBadTokenBecomesAnAuthenticationException(): void
    {
        $client = $this->client(self::json(['error' => 'bad_token', 'error_code' => 8], 401));

        try {
            $client->getCachedFiles(self::MAGNET);
            $this->fail('Expected an AuthenticationException');
        } catch (AuthenticationException $exception) {
            $this->assertSame('bad_token', $exception->getMessage());
            $this->assertSame('8', $exception->getErrorCode());
            $this->assertSame(401, $exception->getCode());
        }
    }

    public function testTooManyRequestsBecomesARateLimitException(): void
    {
        $client = $this->client(new Response(429));

        $this->expectException(RateLimitException::class);

        $client->addMagnet(self::MAGNET);
    }

    private function client(Response ...$responses): RealDebridClient
    {
        return new RealDebridClient(self::TOKEN, $this->http(...$responses), $this->sleeper());
    }

    private static function listing(string $status): Response
    {
        return self::json([
            ['id' => 'OTHER', 'hash' => str_repeat('a', 40), 'status' => 'downloaded'],
            ['id' => 'RD1', 'hash' => strtoupper(self::HASH), 'status' => $status],
        ]);
    }

    /**
     * @param list<string>|null $links
     */
    private static function info(?array $links = null): Response
    {
        $links ??= ['https://real-debrid.com/d/ONE', 'https://real-debrid.com/d/THREE'];

        return self::json([
            'id' => 'RD1',
            'hash' => self::HASH,
            'status' => 'downloaded',
            'files' => [
                ['id' => 1, 'path' => '/Show/Episode 1.mkv', 'bytes' => 1000, 'selected' => 1],
                ['id' => 2, 'path' => '/Show/Episode 2.mkv', 'bytes' => 2000, 'selected' => 0],
                ['id' => 3, 'path' => '/Show/Episode 3.mkv', 'bytes' => 3000, 'selected' => 1],
            ],
            'links' => $links,
        ]);
    }
}
