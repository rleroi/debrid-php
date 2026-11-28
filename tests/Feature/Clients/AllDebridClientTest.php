<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Feature\Clients;

use GuzzleHttp\Psr7\Response;
use RLeroi\Debrid\Clients\AllDebridClient;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\InvalidMagnetException;
use RLeroi\Debrid\Exceptions\TorrentNotFoundException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;

final class AllDebridClientTest extends ClientTestCase
{
    private const API = 'https://api.alldebrid.com/';

    public function testGetCachedFilesFlattensTheFilesTreeOfAReadyMagnet(): void
    {
        $client = $this->client(self::magnets(4), self::files());

        $files = $client->getCachedFiles(self::MAGNET);

        $this->assertSame(
            ['Season 1/Episode 1.mkv', 'Season 1/Extras/Bloopers.mkv', 'readme.txt'],
            array_column($files, 'path'),
        );
        $this->assertSame(456, $files[1]->size);
        $this->assertSame('https://alldebrid.com/f/bloopers', $files[1]->data['l']);

        $status = $this->assertRequest(0, 'GET', self::API . 'v4.1/magnet/status');
        $this->assertSame('Bearer ' . self::TOKEN, $status->getHeaderLine('Authorization'));
        $this->assertSame('', $status->getUri()->getQuery(), 'The API key is not sent in the URL');

        $files = $this->assertRequest(1, 'GET', self::API . 'v4/magnet/files');
        $this->assertSame(['id' => ['77']], self::query($files));
    }

    public function testGetCachedFilesIsEmptyWhenTheMagnetIsNotAdded(): void
    {
        $client = $this->client(self::json(['status' => 'success', 'data' => ['magnets' => []]]));

        $this->assertSame([], $client->getCachedFiles(self::MAGNET));
    }

    public function testGetCachedFilesIsEmptyWhileTheMagnetIsDownloading(): void
    {
        $client = $this->client(self::magnets(1));

        $this->assertSame([], $client->getCachedFiles(self::MAGNET));
        $this->assertCount(1, $this->requests);
    }

    public function testGetLinkUnlocksTheLinkOfTheRequestedFile(): void
    {
        $client = $this->client(
            self::magnets(4),
            self::files(),
            self::json(['status' => 'success', 'data' => ['link' => 'https://cdn.alldebrid.com/bloopers.mkv']]),
        );

        $link = $client->getLink(self::MAGNET, '/Season 1/Extras/Bloopers.mkv');

        $this->assertSame('https://cdn.alldebrid.com/bloopers.mkv', $link);
        $unlock = $this->assertRequest(2, 'POST', self::API . 'v4/link/unlock');
        $this->assertSame(['link' => 'https://alldebrid.com/f/bloopers'], self::form($unlock));
    }

    public function testGetLinkFindsAFileByItsNameWhenThatIsUnambiguous(): void
    {
        $client = $this->client(
            self::magnets(4),
            self::files(),
            self::json(['status' => 'success', 'data' => ['link' => 'https://cdn.alldebrid.com/episode-1.mkv']]),
        );

        $this->assertSame('https://cdn.alldebrid.com/episode-1.mkv', $client->getLink(self::MAGNET, 'Episode 1.mkv'));
    }

    public function testGetLinkReportsADelayedLink(): void
    {
        $client = $this->client(
            self::magnets(4),
            self::files(),
            self::json(['status' => 'success', 'data' => ['delayed' => 123]]),
        );

        $this->expectException(TorrentNotReadyException::class);

        $client->getLink(self::MAGNET, 'readme.txt');
    }

    public function testGetLinkRequiresTheMagnetToBeAdded(): void
    {
        $client = $this->client(self::json(['status' => 'success', 'data' => ['magnets' => []]]));

        $this->expectException(TorrentNotFoundException::class);

        $client->getLink(self::MAGNET, 'readme.txt');
    }

    public function testGetLinkRequiresTheMagnetToBeReady(): void
    {
        $client = $this->client(self::magnets(1));

        $this->expectException(TorrentNotReadyException::class);
        $this->expectExceptionMessage('Current status: Downloading');

        $client->getLink(self::MAGNET, 'readme.txt');
    }

    public function testAddMagnetUploadsTheMagnet(): void
    {
        $client = $this->client(self::json([
            'status' => 'success',
            'data' => ['magnets' => [['magnet' => self::MAGNET, 'hash' => self::HASH, 'id' => 77, 'ready' => true]]],
        ]));

        $this->assertSame('77', $client->addMagnet(self::MAGNET));

        $upload = $this->assertRequest(0, 'POST', self::API . 'v4/magnet/upload');
        $this->assertSame(['magnets' => [self::MAGNET]], self::form($upload));
    }

    public function testAddMagnetReportsARejectedMagnet(): void
    {
        $client = $this->client(self::json([
            'status' => 'success',
            'data' => ['magnets' => [[
                'magnet' => self::MAGNET,
                'error' => ['code' => 'MAGNET_INVALID_URI', 'message' => 'Magnet is not valid'],
            ]]],
        ]));

        try {
            $client->addMagnet(self::MAGNET);
            $this->fail('Expected an InvalidMagnetException');
        } catch (InvalidMagnetException $exception) {
            $this->assertSame('Magnet is not valid', $exception->getMessage());
            $this->assertSame('MAGNET_INVALID_URI', $exception->getErrorCode());
        }
    }

    public function testBadApiKeyBecomesAnAuthenticationException(): void
    {
        $client = $this->client(self::json([
            'status' => 'error',
            'error' => ['code' => 'AUTH_BAD_APIKEY', 'message' => 'The auth apikey is invalid'],
        ], 401));

        try {
            $client->getCachedFiles(self::MAGNET);
            $this->fail('Expected an AuthenticationException');
        } catch (AuthenticationException $exception) {
            $this->assertSame('AUTH_BAD_APIKEY', $exception->getErrorCode());
        }
    }

    public function testAResponseWithoutStatusIsRejected(): void
    {
        $client = $this->client(self::json(['data' => []]));

        $this->expectException(DebridException::class);
        $this->expectExceptionMessage('missing status field');

        $client->getCachedFiles(self::MAGNET);
    }

    private function client(Response ...$responses): AllDebridClient
    {
        return new AllDebridClient(self::TOKEN, $this->http(...$responses), $this->sleeper());
    }

    private static function magnets(int $statusCode): Response
    {
        return self::json(['status' => 'success', 'data' => ['magnets' => [
            ['id' => 1, 'hash' => str_repeat('b', 40), 'statusCode' => 4, 'status' => 'Ready'],
            [
                'id' => 77,
                'hash' => strtoupper(self::HASH),
                'statusCode' => $statusCode,
                'status' => $statusCode === 4 ? 'Ready' : 'Downloading',
            ],
        ]]]);
    }

    private static function files(): Response
    {
        return self::json(['status' => 'success', 'data' => ['magnets' => [[
            'id' => '77',
            'files' => [
                ['n' => 'Season 1', 'e' => [
                    ['n' => 'Episode 1.mkv', 's' => 123, 'l' => 'https://alldebrid.com/f/episode-1'],
                    ['n' => 'Extras', 'e' => [
                        ['n' => 'Bloopers.mkv', 's' => 456, 'l' => 'https://alldebrid.com/f/bloopers'],
                    ]],
                ]],
                ['n' => 'readme.txt', 's' => 7, 'l' => 'https://alldebrid.com/f/readme'],
            ],
        ]]]]);
    }
}
