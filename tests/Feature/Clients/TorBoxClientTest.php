<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Feature\Clients;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use RLeroi\Debrid\Clients\TorBoxClient;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\FileNotFoundException;
use RLeroi\Debrid\Exceptions\InvalidMagnetException;
use RLeroi\Debrid\Exceptions\RateLimitException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;
use RuntimeException;

final class TorBoxClientTest extends ClientTestCase
{
    private const API = 'https://api.torbox.app/v1/api/';
    private const FILE = 'Example/Episode 1.mkv';

    public function testGetCachedFilesListsTheCachedFiles(): void
    {
        $client = $this->client(self::cached());

        $files = $client->getCachedFiles(self::MAGNET);

        $this->assertCount(2, $files);
        $this->assertSame(self::FILE, $files[0]->path);
        $this->assertSame(1000, $files[0]->size);

        $request = $this->assertRequest(0, 'GET', self::API . 'torrents/checkcached');
        $this->assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        $this->assertSame(
            ['hash' => self::HASH, 'format' => 'list', 'list_files' => 'true'],
            self::query($request),
        );
    }

    public function testGetCachedFilesIsEmptyWhenTheTorrentIsNotCached(): void
    {
        $client = $this->client(self::ok(null), self::ok([]));

        $this->assertSame([], $client->getCachedFiles(self::MAGNET));
        $this->assertFalse($client->isFileCached(self::MAGNET, self::FILE));
        $this->assertCount(2, $this->requests, 'An empty result is not remembered: the torrent may get cached');
    }

    public function testIsFileCachedIgnoresLeadingSlashAndRepeatedSpaces(): void
    {
        $client = $this->client(self::cached());

        $this->assertTrue($client->isFileCached(self::MAGNET, '/Example/Episode  1.mkv'));
        $this->assertCount(1, $this->requests, 'The second lookup reuses the listing');
    }

    public function testGetLinkAddsTheTorrentAndRequestsTheLink(): void
    {
        $client = $this->client(
            self::created(),
            self::ok(self::torrent()),
            self::ok('https://cdn.torbox.app/episode-1'),
        );

        $this->assertSame('https://cdn.torbox.app/episode-1', $client->getLink(self::MAGNET, self::FILE));

        $create = $this->assertRequest(0, 'POST', self::API . 'torrents/createtorrent');
        $this->assertSame(
            ['magnet' => self::MAGNET, 'allow_zip' => 'false', 'add_only_if_cached' => 'true'],
            self::form($create),
        );

        $list = $this->assertRequest(1, 'GET', self::API . 'torrents/mylist');
        $this->assertSame(['id' => '42', 'bypass_cache' => 'true'], self::query($list));

        $download = $this->assertRequest(2, 'GET', self::API . 'torrents/requestdl');
        $this->assertSame(
            [
                'token' => self::TOKEN,
                'torrent_id' => '42',
                'file_id' => '0',
                'zip_link' => 'false',
                'redirect' => 'false',
            ],
            self::query($download),
        );
        $this->assertSame([], $this->sleeps, 'No waiting when the torrent is ready right away');
    }

    /**
     * Regression: right after a cached torrent is added, TorBox lists it without files for a moment.
     * The first getLink() used to fail and only a second call worked.
     */
    public function testGetLinkWaitsUntilTheNewlyAddedTorrentListsItsFiles(): void
    {
        $client = $this->client(
            self::created(),
            self::ok(self::torrent(files: [], present: false)),
            self::ok(self::torrent(files: null, present: false)),
            self::ok(self::torrent(present: false)),
            self::ok(self::torrent()),
            self::ok('https://cdn.torbox.app/episode-2'),
        );

        $link = $client->getLink(self::MAGNET, 'Example/Episode 2.mkv');

        $this->assertSame('https://cdn.torbox.app/episode-2', $link);
        $this->assertSame([300, 600, 1000], $this->sleeps);
        $this->assertSame('1', self::query($this->requests[5])['file_id']);
    }

    public function testGetLinkToleratesATorrentThatIsNotListedYet(): void
    {
        $client = $this->client(
            self::created(),
            self::json(['success' => true, 'error' => 'ITEM_NOT_FOUND', 'detail' => 'None', 'data' => null], 404),
            self::json(['success' => false, 'error' => 'ITEM_NOT_FOUND', 'detail' => 'None', 'data' => null], 404),
            self::ok([self::torrent()]),
            self::ok('https://cdn.torbox.app/episode-1'),
        );

        $this->assertSame('https://cdn.torbox.app/episode-1', $client->getLink(self::MAGNET, self::FILE));
    }

    public function testGetLinkGivesUpWhenTheTorrentNeverBecomesReady(): void
    {
        $pending = self::ok(self::torrent(files: [], present: false, state: 'downloading'));
        $client = $this->client(self::created(), $pending, $pending, $pending, $pending, $pending, $pending);

        try {
            $client->getLink(self::MAGNET, self::FILE);
            $this->fail('Expected a TorrentNotReadyException');
        } catch (TorrentNotReadyException $exception) {
            $this->assertStringContainsString('state: downloading', $exception->getMessage());
        }

        $this->assertCount(7, $this->requests, 'One create and six looks at the torrent, no download request');
        $this->assertSame([300, 600, 1000, 1500, 2000], $this->sleeps);
    }

    public function testGetLinkFailsFastWhenTheFileIsNotInTheTorrent(): void
    {
        $client = $this->client(self::created(), self::ok(self::torrent()));

        $this->expectException(FileNotFoundException::class);

        $client->getLink(self::MAGNET, 'Example/Missing.mkv');
    }

    public function testGetLinkReportsATorrentThatIsNotCached(): void
    {
        $client = $this->client(self::json([
            'success' => false,
            'error' => 'DOWNLOAD_NOT_CACHED',
            'detail' => 'Torrent not found in cache.',
            'data' => null,
        ], 404));

        try {
            $client->getLink(self::MAGNET, self::FILE);
            $this->fail('Expected a TorrentNotReadyException');
        } catch (TorrentNotReadyException $exception) {
            $this->assertSame('Torrent not found in cache.', $exception->getMessage());
            $this->assertSame('DOWNLOAD_NOT_CACHED', $exception->getErrorCode());
            $this->assertSame(404, $exception->getCode());
        }
    }

    public function testAddMagnetReturnsTheTorrentId(): void
    {
        $client = $this->client(self::created());

        $this->assertSame('42', $client->addMagnet(self::MAGNET));
        $this->assertSame('false', self::form($this->requests[0])['add_only_if_cached']);
    }

    public function testAddMagnetReturnsTheQueueIdOfAQueuedTorrent(): void
    {
        $client = $this->client(self::ok(['hash' => self::HASH, 'queued_id' => 7]));

        $this->assertSame('7', $client->addMagnet(self::MAGNET));
    }

    public function testAddMagnetAcceptsABareHash(): void
    {
        $client = $this->client(self::created());

        $client->addMagnet(self::HASH);

        $this->assertSame('magnet:?xt=urn:btih:' . self::HASH, self::form($this->requests[0])['magnet']);
    }

    public function testInvalidMagnetIsRejectedBeforeAnyRequest(): void
    {
        $client = $this->client();

        $this->expectException(InvalidMagnetException::class);

        $client->getCachedFiles('magnet:?xt=urn:btih:nope');
    }

    public function testBadTokenBecomesAnAuthenticationException(): void
    {
        $client = $this->client(self::json([
            'success' => false,
            'error' => 'BAD_TOKEN',
            'detail' => 'Your token is invalid or has expired.',
            'data' => null,
        ], 401));

        try {
            $client->getCachedFiles(self::MAGNET);
            $this->fail('Expected an AuthenticationException');
        } catch (AuthenticationException $exception) {
            $this->assertSame('BAD_TOKEN', $exception->getErrorCode());
        }
    }

    public function testRateLimitBecomesARateLimitException(): void
    {
        $client = $this->client(self::json([
            'success' => false,
            'error' => 'RATE_LIMIT_EXCEEDED',
            'detail' => '300 per 1 minute',
            'data' => null,
        ], 429));

        $this->expectException(RateLimitException::class);
        $this->expectExceptionMessage('300 per 1 minute');

        $client->getCachedFiles(self::MAGNET);
    }

    public function testValidationErrorDetailsAreKeptAsJson(): void
    {
        $client = $this->client(self::json(['detail' => [['msg' => 'field required']]], 422));

        $this->expectException(DebridException::class);
        $this->expectExceptionMessage('field required');

        $client->getCachedFiles(self::MAGNET);
    }

    public function testNonJsonErrorPageBecomesADebridException(): void
    {
        $client = $this->client(new Response(502, [], '<html>Bad gateway</html>'));

        $this->expectException(DebridException::class);
        $this->expectExceptionMessage('HTTP 502');

        $client->getCachedFiles(self::MAGNET);
    }

    public function testTransportErrorsAreWrappedWithoutLeakingTheToken(): void
    {
        $url = self::API . 'torrents/requestdl?token=' . self::TOKEN;
        $client = $this->client(
            self::created(),
            self::ok(self::torrent()),
            new ConnectException("cURL error 28: timed out for {$url}", new Request('GET', $url)),
        );

        try {
            $client->getLink(self::MAGNET, self::FILE);
            $this->fail('Expected a DebridException');
        } catch (DebridException $exception) {
            $this->assertStringContainsString('TorBox request failed', $exception->getMessage());
            $this->assertStringNotContainsString(self::TOKEN, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function testRequestsWithoutATokenAreRefused(): void
    {
        $client = new TorBoxClient(null, $this->http());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('You must set the token before calling this method');

        $client->getCachedFiles(self::MAGNET);
    }

    private function client(Response|ConnectException ...$responses): TorBoxClient
    {
        return new TorBoxClient(self::TOKEN, $this->http(...$responses), $this->sleeper());
    }

    private static function ok(mixed $data): Response
    {
        return self::json(['success' => true, 'error' => null, 'detail' => 'ok', 'data' => $data]);
    }

    private static function created(): Response
    {
        return self::ok(['hash' => self::HASH, 'torrent_id' => 42, 'auth_id' => 'user']);
    }

    private static function cached(): Response
    {
        return self::ok([['name' => 'Example', 'size' => 3000, 'hash' => self::HASH, 'files' => self::files()]]);
    }

    /**
     * @param list<array<string, mixed>>|false|null $files False for the torrent's normal files
     * @return array<string, mixed>
     */
    private static function torrent(
        array|false|null $files = false,
        bool $present = true,
        string $state = 'cached',
    ): array
    {
        return [
            'id' => 42,
            'hash' => self::HASH,
            'name' => 'Example',
            'download_state' => $state,
            'download_present' => $present,
            'files' => $files === false ? self::files() : $files,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function files(): array
    {
        return [
            ['id' => 0, 'name' => 'Example/Episode 1.mkv', 'size' => 1000, 'short_name' => 'Episode 1.mkv'],
            ['id' => 1, 'name' => 'Example/Episode  2.mkv', 'size' => 2000, 'short_name' => 'Episode 2.mkv'],
        ];
    }
}
