<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Feature\Clients;

use GuzzleHttp\Psr7\Response;
use RLeroi\Debrid\Clients\EasyDebridClient;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;

final class EasyDebridClientTest extends ClientTestCase
{
    private const API = 'https://easydebrid.com/api/v1/';

    public function testGetCachedFilesListsTheFilesOfACachedTorrent(): void
    {
        $client = $this->client(self::lookup(true));

        $files = $client->getCachedFiles(self::MAGNET);

        $this->assertSame(['Example/Episode 1.mkv', 'Example/Subs/Episode 1.srt'], array_column($files, 'path'));
        $this->assertSame(1000, $files[0]->size);

        $request = $this->assertRequest(0, 'POST', self::API . 'link/lookupdetails');
        $this->assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        $this->assertSame(['urls' => [self::MAGNET]], json_decode((string) $request->getBody(), true));
    }

    public function testGetCachedFilesIsEmptyWhenTheTorrentIsNotCached(): void
    {
        $client = $this->client(self::lookup(false));

        $this->assertSame([], $client->getCachedFiles(self::MAGNET));
    }

    public function testGetLinkGeneratesTheLinkOfTheRequestedFile(): void
    {
        $client = $this->client(self::generated());

        $link = $client->getLink(self::MAGNET, 'Example/Subs/Episode 1.srt');

        $this->assertSame('https://cdn.easydebrid.com/subs', $link);
        $request = $this->assertRequest(0, 'POST', self::API . 'link/generate');
        $this->assertSame(['url' => self::MAGNET], json_decode((string) $request->getBody(), true));
    }

    public function testGetLinkReportsATorrentThatIsNotCached(): void
    {
        $client = $this->client(self::json(['files' => []]));

        $this->expectException(TorrentNotReadyException::class);

        $client->getLink(self::MAGNET, 'Example/Episode 1.mkv');
    }

    public function testAddMagnetConfirmsACachedTorrent(): void
    {
        $client = $this->client(self::lookup(true));

        $this->assertSame(self::HASH, $client->addMagnet(self::MAGNET));
    }

    public function testAddMagnetRefusesATorrentThatIsNotCached(): void
    {
        $client = $this->client(self::lookup(false));

        $this->expectException(TorrentNotReadyException::class);

        $client->addMagnet(self::MAGNET);
    }

    public function testNotLoggedInBecomesAnAuthenticationException(): void
    {
        $client = $this->client(self::json(['message' => 'Not logged in.'], 401));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Not logged in.');

        $client->getCachedFiles(self::MAGNET);
    }

    private function client(Response ...$responses): EasyDebridClient
    {
        return new EasyDebridClient(self::TOKEN, $this->http(...$responses), $this->sleeper());
    }

    private static function lookup(bool $cached): Response
    {
        return self::json(['result' => [[
            'cached' => $cached,
            'files' => $cached ? [
                ['name' => 'Episode 1.mkv', 'folder' => 'Example', 'size' => 1000],
                ['name' => 'Episode 1.srt', 'folder' => 'Example/Subs', 'size' => 20],
            ] : [],
        ]]]);
    }

    private static function generated(): Response
    {
        $cdn = 'https://cdn.easydebrid.com/';

        return self::json(['files' => [
            ['filename' => 'Episode 1.mkv', 'directory' => ['Example'], 'size' => 1000, 'url' => $cdn . 'episode-1'],
            ['filename' => 'Episode 1.srt', 'directory' => ['Example', 'Subs'], 'size' => 20, 'url' => $cdn . 'subs'],
        ]]);
    }
}
