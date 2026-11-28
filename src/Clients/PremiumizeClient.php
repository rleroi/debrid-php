<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Clients;

use GuzzleHttp\RequestOptions;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\RateLimitException;
use RLeroi\Debrid\Mappers\PremiumizeMapper;
use RLeroi\Debrid\Support\Arr;
use RLeroi\Debrid\Support\Magnet;

/**
 * @see https://app.swaggerhub.com/apis-docs/premiumize.me/api
 */
final class PremiumizeClient extends AbstractClient
{
    private const BASE_URL = 'https://www.premiumize.me/api/';

    /** @var array<string, class-string<DebridException>> Keyed by a fragment of Premiumize's error message */
    private const ERRORS = [
        'not logged in' => AuthenticationException::class,
        'account not premium' => AuthenticationException::class,
        'rate limit exceeded' => RateLimitException::class,
    ];

    public function addMagnet(string $magnet): string
    {
        $response = $this->request('POST', 'transfer/create', [
            RequestOptions::FORM_PARAMS => ['src' => Magnet::uri($magnet)],
        ]);

        return Arr::string($response, 'id') ?? throw new DebridException('Failed to add magnet');
    }

    protected function name(): string
    {
        return 'Premiumize';
    }

    protected function baseUrl(): string
    {
        return self::BASE_URL;
    }

    protected function authorize(array $options, string $token): array
    {
        $query = is_array($options[RequestOptions::QUERY] ?? null) ? $options[RequestOptions::QUERY] : [];
        $options[RequestOptions::QUERY] = $query + ['apikey' => $token];

        return $options;
    }

    protected function failure(int $status, array $data): ?DebridException
    {
        if ($data !== [] && Arr::string($data, 'status') !== 'error' && $status < 400) {
            return null;
        }

        $message = Arr::string($data, 'message') ?? 'Unknown API error';
        foreach (self::ERRORS as $fragment => $class) {
            if (str_contains(strtolower($message), $fragment)) {
                return $this->error($message, $status, null, $class);
            }
        }

        return $this->error($message, $status);
    }

    protected function fetchFiles(string $magnet, string $hash): array
    {
        try {
            $response = $this->request('POST', 'transfer/directdl', [
                RequestOptions::FORM_PARAMS => ['src' => Magnet::uri($magnet)],
            ]);
        } catch (AuthenticationException | RateLimitException $exception) {
            throw $exception;
        } catch (DebridException $exception) {
            // directdl also fails for a torrent that is simply not cached: only that case is "no files".
            if ($this->isCached($magnet)) {
                throw $exception;
            }

            return [];
        }

        return (new PremiumizeMapper())->mapFiles($response);
    }

    protected function resolveLink(string $magnet, string $hash, string $path): string
    {
        $file = $this->requireFile($this->files($magnet, $hash), $path);

        return Arr::string($file->data, 'stream_link')
            ?? Arr::string($file->data, 'link')
            ?? throw new DebridException('No download link available for the specified file');
    }

    /**
     * @throws DebridException
     */
    private function isCached(string $magnet): bool
    {
        $response = $this->request('GET', 'cache/check', [
            RequestOptions::QUERY => ['items[]' => Magnet::uri($magnet)],
        ]);

        return Arr::bool($response, 'response', 0);
    }
}
