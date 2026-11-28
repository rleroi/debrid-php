<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Clients;

use GuzzleHttp\RequestOptions;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\RateLimitException;
use RLeroi\Debrid\Exceptions\TorrentNotFoundException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;
use RLeroi\Debrid\Mappers\DebridLinkMapper;
use RLeroi\Debrid\Support\Arr;
use RLeroi\Debrid\Support\Magnet;

/**
 * Debrid-Link has no cache lookup (the endpoint was removed): a torrent has to
 * be in the seedbox (see addMagnet()) before its files and links are available.
 *
 * @see https://debrid-link.com/api_doc/v2/introduction
 */
final class DebridLinkClient extends AbstractClient
{
    private const BASE_URL = 'https://debrid-link.com/api/v2/';

    /** seedbox/list accepts 20 to 100 torrents per page. */
    private const LIST_PAGE_SIZE = 100;
    private const LIST_MAX_PAGES = 20;

    /** @var array<string, class-string<DebridException>> */
    private const ERRORS = [
        'badToken' => AuthenticationException::class,
        'accountLocked' => AuthenticationException::class,
        'unverifiedEmail' => AuthenticationException::class,
        'floodDetected' => RateLimitException::class,
    ];

    public function addMagnet(string $magnet): string
    {
        $torrent = $this->findTorrent(Magnet::hash($magnet));
        if ($torrent === null) {
            $response = $this->request('POST', 'seedbox/add', [
                RequestOptions::FORM_PARAMS => [
                    'url' => Magnet::uri($magnet),
                    'async' => 'true', // do not wait for the torrent's metadata
                ],
            ]);
            $torrent = Arr::array($response, 'value');
        }

        return Arr::string($torrent, 'id')
            ?? throw new DebridException('Failed to add magnet: No torrent ID returned');
    }

    protected function name(): string
    {
        return 'Debrid-Link';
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
        $code = Arr::string($data, 'error');
        if ($code === null && $status < 400 && Arr::get($data, 'success') !== false) {
            return null;
        }

        return $this->error(
            Arr::string($data, 'error_description') ?? $code ?? '',
            $status,
            $code,
            self::ERRORS[$code ?? ''] ?? null,
        );
    }

    protected function fetchFiles(string $magnet, string $hash): array
    {
        $torrent = $this->findTorrent($hash)
            ?? throw new TorrentNotFoundException('Torrent is not added. Please add it first using addMagnet().');

        $progress = Arr::int($torrent, 'downloadPercent') ?? 0;
        if ($progress !== 100) {
            throw new TorrentNotReadyException("Torrent is not ready. Downloaded: {$progress}%");
        }

        return (new DebridLinkMapper())->mapFiles($torrent);
    }

    protected function resolveLink(string $magnet, string $hash, string $path): string
    {
        $file = $this->requireFile($this->files($magnet, $hash), $path);

        return Arr::string($file->data, 'downloadUrl')
            ?? throw new DebridException('No download link available for the specified file');
    }

    /**
     * Find the seedbox torrent for a hash.
     *
     * @return array<array-key, mixed>|null
     * @throws DebridException
     */
    private function findTorrent(string $hash): ?array
    {
        for ($page = 0; $page < self::LIST_MAX_PAGES; $page++) {
            $response = $this->request('GET', 'seedbox/list', [
                RequestOptions::QUERY => ['page' => $page, 'perPage' => self::LIST_PAGE_SIZE],
            ]);

            $torrents = Arr::rows($response, 'value');
            foreach ($torrents as $torrent) {
                if (strtolower(Arr::string($torrent, 'hashString') ?? '') === $hash) {
                    return $torrent;
                }
            }

            if ($torrents === [] || $page + 1 >= (Arr::int($response, 'pagination', 'pages') ?? 0)) {
                break;
            }
        }

        return null;
    }
}
