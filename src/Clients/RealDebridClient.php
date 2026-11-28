<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Clients;

use GuzzleHttp\RequestOptions;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\RateLimitException;
use RLeroi\Debrid\Exceptions\TorrentNotFoundException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;
use RLeroi\Debrid\Mappers\RealDebridMapper;
use RLeroi\Debrid\Support\Arr;
use RLeroi\Debrid\Support\Magnet;

/**
 * Real-Debrid has no cache lookup: a torrent has to be in the account (see
 * addMagnet()) before its files and links are available.
 *
 * @see https://api.real-debrid.com/
 */
final class RealDebridClient extends AbstractClient
{
    private const BASE_URL = 'https://api.real-debrid.com/rest/1.0/';

    private const STATUS_DOWNLOADED = 'downloaded';
    private const STATUS_CONVERTING = 'magnet_conversion';
    private const STATUS_WAITING_SELECTION = 'waiting_files_selection';

    /** Torrents in these states never finish: they are ignored so the magnet can be added again. */
    private const FAILED_STATUSES = ['magnet_error', 'error', 'virus', 'dead'];

    /** The torrent list is paginated (default 100 per page); read it in large pages. */
    private const LIST_PAGE_SIZE = 1000;
    private const LIST_MAX_PAGES = 10;

    /** Waits (in milliseconds) while a new magnet is being converted, before its files can be selected. */
    private const CONVERSION_POLL_DELAYS_MS = [0, 500, 1000, 1500];

    /** @var array<int, class-string<DebridException>> Keyed by Real-Debrid's numeric error_code */
    private const ERRORS = [
        5 => RateLimitException::class, // Slow down
        7 => TorrentNotFoundException::class, // Resource not found
        8 => AuthenticationException::class, // Bad token
        9 => AuthenticationException::class, // Permission denied
        14 => AuthenticationException::class, // Account locked
        15 => AuthenticationException::class, // Account not activated
        20 => AuthenticationException::class, // Hoster not available for free users
        34 => RateLimitException::class, // Too many requests
    ];

    public function addMagnet(string $magnet): string
    {
        $torrent = $this->findTorrent(Magnet::hash($magnet));
        $id = $torrent['id'] ?? $this->createTorrent($magnet);

        // A torrent only starts once its files are selected. Also finishes a selection that an earlier call
        // could not make because the magnet was still being converted.
        $needsSelection = $torrent === null
            || in_array($torrent['status'], [self::STATUS_CONVERTING, self::STATUS_WAITING_SELECTION], true);
        if ($needsSelection) {
            $this->selectAllFiles($id);
        }

        return $id;
    }

    protected function name(): string
    {
        return 'Real-Debrid';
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
        $message = Arr::string($data, 'error');
        if ($message === null) {
            return $status >= 400 ? $this->error('', $status) : null;
        }

        $code = Arr::int($data, 'error_code');

        return $this->error(
            $message,
            $status,
            $code === null ? null : (string) $code,
            self::ERRORS[$code ?? 0] ?? null,
        );
    }

    protected function fetchFiles(string $magnet, string $hash): array
    {
        $torrent = $this->findTorrent($hash)
            ?? throw new TorrentNotFoundException('Torrent is not added. Please add it first using addMagnet().');
        $this->assertDownloaded($torrent['status']);

        $info = $this->request('GET', "torrents/info/{$torrent['id']}");
        $this->assertDownloaded(Arr::string($info, 'status') ?? '');

        return (new RealDebridMapper())->mapFiles($info);
    }

    protected function resolveLink(string $magnet, string $hash, string $path): string
    {
        $file = $this->requireFile($this->files($magnet, $hash), $path);
        $link = Arr::string($file->data, 'link')
            ?? throw new DebridException('No download link available for the specified file');

        // Unrestrict the hoster link to get the actual download URL
        $response = $this->request('POST', 'unrestrict/link', [
            RequestOptions::FORM_PARAMS => ['link' => $link],
        ]);

        return Arr::string($response, 'download')
            ?? throw new DebridException('Failed to unrestrict download link');
    }

    /**
     * @throws TorrentNotReadyException
     */
    private function assertDownloaded(string $status): void
    {
        if ($status !== self::STATUS_DOWNLOADED) {
            throw new TorrentNotReadyException("Torrent is not ready. Current status: {$status}");
        }
    }

    /**
     * Find the account's usable torrent for a hash, preferring a downloaded one when it was added more than once.
     *
     * @return array{id: string, status: string}|null
     * @throws DebridException
     */
    private function findTorrent(string $hash): ?array
    {
        $found = null;
        for ($page = 1; $page <= self::LIST_MAX_PAGES; $page++) {
            $torrents = Arr::rows($this->request('GET', 'torrents', [
                RequestOptions::QUERY => ['page' => $page, 'limit' => self::LIST_PAGE_SIZE],
            ]));

            foreach ($torrents as $torrent) {
                $id = Arr::string($torrent, 'id');
                if ($id === null || strtolower(Arr::string($torrent, 'hash') ?? '') !== $hash) {
                    continue;
                }

                $status = Arr::string($torrent, 'status') ?? '';
                if (in_array($status, self::FAILED_STATUSES, true)) {
                    continue;
                }

                if ($status === self::STATUS_DOWNLOADED) {
                    return ['id' => $id, 'status' => $status];
                }

                $found ??= ['id' => $id, 'status' => $status];
            }

            if ($found !== null || count($torrents) < self::LIST_PAGE_SIZE) {
                break;
            }
        }

        return $found;
    }

    /**
     * @throws DebridException
     */
    private function createTorrent(string $magnet): string
    {
        $response = $this->request('POST', 'torrents/addMagnet', [
            RequestOptions::FORM_PARAMS => ['magnet' => Magnet::uri($magnet)],
        ]);

        return Arr::string($response, 'id')
            ?? throw new DebridException('Failed to add magnet: No torrent ID returned');
    }

    /**
     * Select every file once Real-Debrid has converted the magnet and knows its files.
     *
     * @throws DebridException
     */
    private function selectAllFiles(string $torrentId): void
    {
        foreach (self::CONVERSION_POLL_DELAYS_MS as $delay) {
            $this->pause($delay);

            try {
                $status = Arr::string($this->request('GET', "torrents/info/{$torrentId}"), 'status');
            } catch (TorrentNotFoundException) {
                continue; // a torrent is not always visible right after it was added
            }

            if ($status === self::STATUS_CONVERTING) {
                continue;
            }

            if ($status === self::STATUS_WAITING_SELECTION) {
                $this->request('POST', "torrents/selectFiles/{$torrentId}", [
                    RequestOptions::FORM_PARAMS => ['files' => 'all'],
                ]);
            }

            return;
        }
    }
}
