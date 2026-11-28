<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Clients;

use GuzzleHttp\RequestOptions;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\InvalidMagnetException;
use RLeroi\Debrid\Exceptions\TorrentNotFoundException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;
use RLeroi\Debrid\Mappers\AllDebridMapper;
use RLeroi\Debrid\Support\Arr;
use RLeroi\Debrid\Support\Magnet;

/**
 * AllDebrid has no cache lookup: a magnet has to be in the account (see
 * addMagnet()) before its files and links are available.
 *
 * @see https://docs.alldebrid.com/
 */
final class AllDebridClient extends AbstractClient
{
    private const BASE_URL = 'https://api.alldebrid.com/';

    /** Magnet status code "Ready"; lower codes are still processing, higher codes are errors. */
    private const STATUS_READY = 4;

    /** @var array<string, class-string<DebridException>> */
    private const ERRORS = [
        'AUTH_MISSING_APIKEY' => AuthenticationException::class,
        'AUTH_BAD_APIKEY' => AuthenticationException::class,
        'AUTH_BLOCKED' => AuthenticationException::class,
        'AUTH_USER_BANNED' => AuthenticationException::class,
        'MAGNET_MUST_BE_PREMIUM' => AuthenticationException::class,
        'MAGNET_NO_URI' => InvalidMagnetException::class,
        'MAGNET_INVALID_URI' => InvalidMagnetException::class,
        'MAGNET_INVALID_ID' => TorrentNotFoundException::class,
        'MAGNET_PROCESSING' => TorrentNotReadyException::class,
    ];

    public function addMagnet(string $magnet): string
    {
        // No lookup first: AllDebrid hands back the known magnet when it is uploaded again.
        $response = $this->request('POST', 'v4/magnet/upload', [
            RequestOptions::FORM_PARAMS => ['magnets[]' => Magnet::uri($magnet)],
        ]);

        $uploaded = Arr::array($response, 'data', 'magnets', 0);
        $this->throwOnItemError($uploaded);

        return Arr::string($uploaded, 'id')
            ?? throw new DebridException('Failed to upload magnet: No magnet ID returned');
    }

    protected function name(): string
    {
        return 'AllDebrid';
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
        $state = Arr::string($data, 'status');
        if ($state === 'error') {
            return $this->itemError(Arr::array($data, 'error'), $status);
        }

        if ($status >= 400) {
            return $this->error('', $status);
        }

        return $state === null ? $this->error('Invalid response format: missing status field', $status) : null;
    }

    protected function fetchFiles(string $magnet, string $hash): array
    {
        $found = $this->findMagnet($hash)
            ?? throw new TorrentNotFoundException('Magnet is not added. Please add it first using addMagnet().');
        if ($found['statusCode'] !== self::STATUS_READY) {
            throw new TorrentNotReadyException("Magnet is not ready. Current status: {$found['status']}");
        }

        $response = $this->request('GET', 'v4/magnet/files', [
            RequestOptions::QUERY => ['id[]' => $found['id']],
        ]);
        $this->throwOnItemError(Arr::array($response, 'data', 'magnets', 0));

        return (new AllDebridMapper())->mapFiles($response);
    }

    protected function resolveLink(string $magnet, string $hash, string $path): string
    {
        $file = $this->requireFile($this->files($magnet, $hash), $path);
        $link = Arr::string($file->data, 'l')
            ?? throw new DebridException('No download link available for the specified file');

        $response = $this->request('POST', 'v4/link/unlock', [
            RequestOptions::FORM_PARAMS => ['link' => $link],
        ]);

        $unlocked = Arr::string($response, 'data', 'link');
        if ($unlocked === null && Arr::get($response, 'data', 'delayed') !== null) {
            throw new TorrentNotReadyException('AllDebrid is still generating this link. Try again in a moment.');
        }

        return $unlocked ?? throw new DebridException('Failed to unrestrict AllDebrid link');
    }

    /**
     * Find the account's magnet for a hash.
     *
     * @return array{id: string, statusCode: int, status: string}|null
     * @throws DebridException
     */
    private function findMagnet(string $hash): ?array
    {
        $response = $this->request('GET', 'v4.1/magnet/status');

        foreach (Arr::rows($response, 'data', 'magnets') as $magnet) {
            $id = Arr::string($magnet, 'id');
            if ($id !== null && strtolower(Arr::string($magnet, 'hash') ?? '') === $hash) {
                return [
                    'id' => $id,
                    'statusCode' => Arr::int($magnet, 'statusCode') ?? -1,
                    'status' => Arr::string($magnet, 'status') ?? 'unknown',
                ];
            }
        }

        return null;
    }

    /**
     * Endpoints that take a list answer "success" and report problems per item.
     *
     * @param array<array-key, mixed> $item
     * @throws DebridException
     */
    private function throwOnItemError(array $item): void
    {
        if (is_array($item['error'] ?? null)) {
            throw $this->itemError($item['error'], 200);
        }
    }

    /**
     * @param array<array-key, mixed> $error AllDebrid error object: {code, message}
     */
    private function itemError(array $error, int $status): DebridException
    {
        $code = Arr::string($error, 'code');

        return $this->error(
            Arr::string($error, 'message') ?? 'Unknown error',
            $status,
            $code,
            self::ERRORS[$code ?? ''] ?? null,
        );
    }
}
