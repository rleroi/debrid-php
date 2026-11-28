<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Clients;

use GuzzleHttp\RequestOptions;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;
use RLeroi\Debrid\Mappers\EasyDebridMapper;
use RLeroi\Debrid\Support\Arr;
use RLeroi\Debrid\Support\Magnet;

/**
 * EasyDebrid only serves torrents that are already cached: there is no
 * account library and nothing can be queued for download.
 *
 * @see https://easydebrid.com/
 */
final class EasyDebridClient extends AbstractClient
{
    private const BASE_URL = 'https://easydebrid.com/api/v1/';

    /** @var array<string, class-string<DebridException>> Keyed by a fragment of EasyDebrid's error message */
    private const ERRORS = [
        'not logged in' => AuthenticationException::class,
        'account not premium' => AuthenticationException::class,
    ];

    /**
     * EasyDebrid cannot download new torrents, so this only confirms that the torrent is cached.
     *
     * @return string The torrent's info hash (EasyDebrid has no torrent ids)
     */
    public function addMagnet(string $magnet): string
    {
        $hash = Magnet::hash($magnet);
        if ($this->files($magnet, $hash) === []) {
            throw new TorrentNotReadyException('Torrent is not cached; EasyDebrid cannot download new torrents');
        }

        return $hash;
    }

    protected function name(): string
    {
        return 'EasyDebrid';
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
        if ($status < 400) {
            return null;
        }

        $message = Arr::string($data, 'message') ?? '';
        foreach (self::ERRORS as $fragment => $class) {
            if (str_contains(strtolower($message), $fragment)) {
                return $this->error($message, $status, null, $class);
            }
        }

        return $this->error($message, $status);
    }

    protected function fetchFiles(string $magnet, string $hash): array
    {
        $response = $this->request('POST', 'link/lookupdetails', [
            RequestOptions::JSON => ['urls' => [Magnet::uri($magnet)]],
        ]);

        return Arr::bool($response, 'result', 0, 'cached') ? (new EasyDebridMapper())->mapFiles($response) : [];
    }

    protected function resolveLink(string $magnet, string $hash, string $path): string
    {
        $response = $this->request('POST', 'link/generate', [
            RequestOptions::JSON => ['url' => Magnet::uri($magnet)],
        ]);

        $files = (new EasyDebridMapper())->mapFiles($response);
        if ($files === []) {
            throw new TorrentNotReadyException('Torrent is not cached on EasyDebrid');
        }

        return Arr::string($this->requireFile($files, $path)->data, 'url')
            ?? throw new DebridException('No download link available for the specified file');
    }
}
