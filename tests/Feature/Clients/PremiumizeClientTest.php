<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Feature\Clients;

use GuzzleHttp\Psr7\Response;
use RLeroi\Debrid\Clients\PremiumizeClient;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\FileNotFoundException;

final class PremiumizeClientTest extends ClientTestCase
{
    private const API = 'https://www.premiumize.me/api/';

    public function testGetCachedFilesListsTheFilesWithoutTheRootFolder(): void
    {
        $client = $this->client(self::directDownload());

        $files = $client->getCachedFiles(self::MAGNET);

        $this->assertSame(['Episode 1.mkv', 'Subs/Episode 1.srt'], array_column($files, 'path'));
        $this->assertSame(1000, $files[0]->size);

        $request = $this->assertRequest(0, 'POST', self::API . 'transfer/directdl');
        $this->assertSame(['apikey' => self::TOKEN], self::query($request));
        $this->assertSame(['src' => self::MAGNET], self::form($request));
    }

    public function testGetCachedFilesIsEmptyWhenDirectDownloadFailsForAnUncachedTorrent(): void
    {
        $client = $this->client(
            self::json(['status' => 'error', 'message' => 'Unsupported link for direct download']),
            self::json(['status' => 'success', 'response' => [false]]),
        );

        $this->assertSame([], $client->getCachedFiles(self::MAGNET));

        $check = $this->assertRequest(1, 'GET', self::API . 'cache/check');
        $this->assertSame(['items' => [self::MAGNET], 'apikey' => self::TOKEN], self::query($check));
    }

    public function testGetCachedFilesKeepsTheErrorOfACachedTorrent(): void
    {
        $client = $this->client(
            self::json(['status' => 'error', 'message' => 'Fair use limit reached!']),
            self::json(['status' => 'success', 'response' => [true]]),
        );

        $this->expectException(DebridException::class);
        $this->expectExceptionMessage('Fair use limit reached!');

        $client->getCachedFiles(self::MAGNET);
    }

    public function testGetLinkPrefersTheStreamLink(): void
    {
        $client = $this->client(self::directDownload());

        $this->assertSame('https://premiumize.me/stream/episode-1', $client->getLink(self::MAGNET, 'Episode 1.mkv'));
    }

    public function testGetLinkFallsBackToTheDownloadLink(): void
    {
        $client = $this->client(self::directDownload());

        $this->assertSame('https://premiumize.me/dl/subs', $client->getLink(self::MAGNET, 'Subs/Episode 1.srt'));
    }

    public function testGetLinkNeedsNoRequestAfterGetCachedFiles(): void
    {
        $client = $this->client(self::directDownload());

        $files = $client->getCachedFiles(self::MAGNET);
        $client->getLink(self::MAGNET, $files[0]->path);
        $this->assertTrue($client->isFileCached(self::MAGNET, $files[1]->path));

        $this->assertCount(1, $this->requests);
    }

    public function testGetLinkRejectsAnUnknownFile(): void
    {
        $client = $this->client(self::directDownload());

        $this->expectException(FileNotFoundException::class);

        $client->getLink(self::MAGNET, 'Episode 9.mkv');
    }

    public function testAddMagnetCreatesATransfer(): void
    {
        $client = $this->client(self::json(['status' => 'success', 'id' => 'abc123', 'name' => 'Example']));

        $this->assertSame('abc123', $client->addMagnet(self::MAGNET));

        $request = $this->assertRequest(0, 'POST', self::API . 'transfer/create');
        $this->assertSame(['src' => self::MAGNET], self::form($request));
    }

    public function testNotLoggedInBecomesAnAuthenticationException(): void
    {
        $client = $this->client(self::json(['status' => 'error', 'message' => 'Not logged in.']));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Not logged in.');

        $client->getCachedFiles(self::MAGNET);
    }

    public function testChangingTheTokenDropsReusedListings(): void
    {
        $client = $this->client(self::directDownload(), self::directDownload());

        $client->getCachedFiles(self::MAGNET);
        $client->setToken('another-token');
        $client->getCachedFiles(self::MAGNET);

        $this->assertCount(2, $this->requests);
        $this->assertSame(['apikey' => 'another-token'], self::query($this->requests[1]));
    }

    private function client(Response ...$responses): PremiumizeClient
    {
        return new PremiumizeClient(self::TOKEN, $this->http(...$responses), $this->sleeper());
    }

    private static function directDownload(): Response
    {
        return self::json([
            'status' => 'success',
            'content' => [
                [
                    'path' => 'Example/Episode 1.mkv',
                    'size' => 1000,
                    'link' => 'https://premiumize.me/dl/episode-1',
                    'stream_link' => 'https://premiumize.me/stream/episode-1',
                ],
                [
                    'path' => 'Example/Subs/Episode 1.srt',
                    'size' => '20',
                    'link' => 'https://premiumize.me/dl/subs',
                    'stream_link' => null,
                ],
            ],
        ]);
    }
}
