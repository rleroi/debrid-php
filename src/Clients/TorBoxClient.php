<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Clients;

use GuzzleHttp\RequestOptions;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\InvalidMagnetException;
use RLeroi\Debrid\Exceptions\RateLimitException;
use RLeroi\Debrid\Exceptions\TorrentNotFoundException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;
use RLeroi\Debrid\Mappers\TorBoxMapper;
use RLeroi\Debrid\Support\Arr;
use RLeroi\Debrid\Support\Magnet;

/**
 * @see https://api.torbox.app/docs
 */
final class TorBoxClient extends AbstractClient
{
    private const BASE_URL = 'https://api.torbox.app/v1/api/';

    /**
     * Waits (in milliseconds) before each look at a torrent that was just added.
     *
     * createtorrent answers before TorBox has attached the cached download to the
     * account: for a moment mylist reports the torrent without its files. Looking
     * only once made the first getLink() of a cached torrent fail while a second
     * call worked, so keep looking for a few seconds instead.
     */
    private const READY_POLL_DELAYS_MS = [0, 300, 600, 1000, 1500, 2000];

    /** @var array<string, class-string<DebridException>> */
    private const ERRORS = [
        'NO_AUTH' => AuthenticationException::class,
        'BAD_TOKEN' => AuthenticationException::class,
        'AUTH_ERROR' => AuthenticationException::class,
        'PLAN_RESTRICTED_FEATURE' => AuthenticationException::class,
        'RATE_LIMIT_EXCEEDED' => RateLimitException::class,
        'DOWNLOAD_NOT_CACHED' => TorrentNotReadyException::class,
        'ITEM_NOT_FOUND' => TorrentNotFoundException::class,
        'BOZO_TORRENT' => InvalidMagnetException::class,
        'INVALID_HASH' => InvalidMagnetException::class,
    ];

    public function addMagnet(string $magnet): string
    {
        $created = $this->createTorrent($magnet, onlyIfCached: false);

        // An uncached torrent can be queued instead of started: it then only has a queue id.
        return Arr::string($created, 'torrent_id')
            ?? Arr::string($created, 'queued_id')
            ?? throw new DebridException('Failed to add magnet: No torrent ID returned');
    }

    protected function name(): string
    {
        return 'TorBox';
    }

    protected function baseUrl(): string
    {
        return self::BASE_URL;
    }

    protected function authorize(array $options, string $token): array
    {
        $options[RequestOptions::HEADERS] = ['Authorization' => 'Bearer ' . $token];

        return $options;
    }

    protected function failure(int $status, array $data): ?DebridException
    {
        // Every TorBox response is an envelope with a "success" flag.
        if (Arr::get($data, 'success') === true) {
            return null;
        }

        $code = Arr::string($data, 'error');
        $detail = Arr::get($data, 'detail');
        $message = is_string($detail) ? $detail : (string) json_encode($detail ?? $code);

        return $this->error($message, $status, $code, self::ERRORS[$code ?? ''] ?? null);
    }

    protected function fetchFiles(string $magnet, string $hash): array
    {
        $response = $this->request('GET', 'torrents/checkcached', [
            RequestOptions::QUERY => [
                'hash' => $hash,
                'format' => 'list',
                'list_files' => 'true',
            ],
        ]);

        return (new TorBoxMapper())->mapFiles($response);
    }

    protected function resolveLink(string $magnet, string $hash, string $path): string
    {
        // Adds the cached torrent to the account (TorBox only adds it once).
        $created = $this->createTorrent($magnet, onlyIfCached: true);
        $torrentId = Arr::int($created, 'torrent_id')
            ?? throw new TorrentNotReadyException('Failed to create torrent, maybe torrent is not cached?');

        $response = $this->request('GET', 'torrents/requestdl', [
            RequestOptions::QUERY => [
                'token' => $this->token(), // this endpoint authenticates through the query string
                'torrent_id' => $torrentId,
                'file_id' => $this->findFileId($torrentId, $path),
                'zip_link' => 'false',
                'redirect' => 'false',
            ],
        ]);

        return Arr::string($response, 'data')
            ?? throw new DebridException('TorBox did not return a download link');
    }

    /**
     * @return array<array-key, mixed> The created torrent: {torrent_id, hash} or {queued_id, hash}
     * @throws DebridException
     */
    private function createTorrent(string $magnet, bool $onlyIfCached): array
    {
        $response = $this->request('POST', 'torrents/createtorrent', [
            RequestOptions::FORM_PARAMS => [
                'magnet' => Magnet::uri($magnet),
                'allow_zip' => 'false',
                'add_only_if_cached' => $onlyIfCached ? 'true' : 'false',
            ],
        ]);

        return Arr::array($response, 'data');
    }

    /**
     * Wait until the torrent's download is present in the account, then return the id of the requested file.
     *
     * @throws DebridException
     */
    private function findFileId(int $torrentId, string $path): int
    {
        $state = 'unknown';
        foreach (self::READY_POLL_DELAYS_MS as $delay) {
            $this->pause($delay);

            $torrent = $this->torrent($torrentId);
            $state = Arr::string($torrent, 'download_state') ?? $state;
            $files = (new TorBoxMapper())->mapFiles(['data' => $torrent]);
            if ($files === [] || !Arr::bool($torrent, 'download_present')) {
                continue;
            }

            return Arr::int($this->requireFile($files, $path)->data, 'id')
                ?? throw new DebridException("TorBox did not return a file id for '{$path}'");
        }

        throw new TorrentNotReadyException(
            "TorBox has not made torrent {$torrentId} available yet (state: {$state}). Try again in a moment.",
        );
    }

    /**
     * The account's torrent, or an empty array while TorBox does not list it yet.
     *
     * @return array<array-key, mixed>
     * @throws DebridException
     */
    private function torrent(int $torrentId): array
    {
        try {
            $response = $this->request('GET', 'torrents/mylist', [
                RequestOptions::QUERY => [
                    'id' => $torrentId,
                    'bypass_cache' => 'true', // the list is cached server side and would not include a new torrent
                ],
            ]);
        } catch (TorrentNotFoundException) {
            return [];
        }

        // With an id TorBox returns the torrent itself, but be lenient towards a one-item list.
        $data = Arr::array($response, 'data');

        return array_is_list($data) ? Arr::array($data, 0) : $data;
    }
}
