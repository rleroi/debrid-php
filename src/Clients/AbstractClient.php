<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Clients;

use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use JsonException;
use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Exceptions\AuthenticationException;
use RLeroi\Debrid\Exceptions\DebridException;
use RLeroi\Debrid\Exceptions\FileNotFoundException;
use RLeroi\Debrid\Exceptions\RateLimitException;
use RLeroi\Debrid\Exceptions\TorrentNotFoundException;
use RLeroi\Debrid\Exceptions\TorrentNotReadyException;
use RLeroi\Debrid\Support\Magnet;
use RLeroi\Debrid\Support\MemoryCache;
use RLeroi\Debrid\Support\PathMatcher;
use RuntimeException;

/**
 * Shared plumbing for all providers: HTTP transport, JSON decoding, error
 * mapping, magnet parsing, path matching and a short-lived file listing cache.
 *
 * A provider only describes its API: how to authenticate, how to recognise an
 * error, how to list the files of a torrent and how to turn a file into a link.
 */
abstract class AbstractClient implements ClientStrategy
{
    private const TIMEOUT_SECONDS = 30;
    private const CONNECT_TIMEOUT_SECONDS = 10;

    /** How long a file listing may be reused by follow-up calls on this instance. */
    private const LISTING_TTL_SECONDS = 60;

    private ?string $token = null;
    private readonly ClientInterface $http;
    private readonly MemoryCache $listings;

    /** @var Closure(int): void */
    private readonly Closure $sleeper;

    /**
     * @param (Closure(int): void)|null $sleeper Waits the given number of milliseconds (replaceable in tests)
     */
    public function __construct(?string $token = null, ?ClientInterface $http = null, ?Closure $sleeper = null)
    {
        $this->http = $http ?? new GuzzleClient([
            RequestOptions::TIMEOUT => self::TIMEOUT_SECONDS,
            RequestOptions::CONNECT_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            // Ask for compressed responses: torrent lists can be large.
            RequestOptions::DECODE_CONTENT => 'gzip',
        ]);
        $this->listings = new MemoryCache(self::LISTING_TTL_SECONDS);
        $this->sleeper = $sleeper ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };

        if ($token !== null && $token !== '') {
            $this->setToken($token);
        }
    }

    final public function setToken(string $token): void
    {
        if ($token === '') {
            throw new InvalidArgumentException('Token cannot be empty');
        }

        if ($token !== $this->token) {
            $this->listings->flush();
        }

        $this->token = $token;
    }

    final public function getCachedFiles(string $magnet): array
    {
        try {
            return $this->files($magnet, Magnet::hash($magnet));
        } catch (TorrentNotFoundException | TorrentNotReadyException) {
            return [];
        }
    }

    final public function isFileCached(string $magnet, string $path): bool
    {
        return PathMatcher::find($this->getCachedFiles($magnet), $path) !== null;
    }

    final public function getLink(string $magnet, string $path): string
    {
        $hash = Magnet::hash($magnet);

        try {
            return $this->resolveLink($magnet, $hash, $path);
        } catch (DebridException $exception) {
            // The listing may be stale (torrent removed, link expired): look it up again next time.
            $this->listings->forget($hash);

            throw $exception;
        }
    }

    /**
     * Human-readable provider name, used in error messages.
     */
    abstract protected function name(): string;

    /**
     * Base URL of the API, with a trailing slash.
     */
    abstract protected function baseUrl(): string;

    /**
     * Add the credentials to the request options.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    abstract protected function authorize(array $options, string $token): array;

    /**
     * Turn an API response into an exception when it describes a failure.
     *
     * @param array<array-key, mixed> $data Decoded response body
     */
    abstract protected function failure(int $status, array $data): ?DebridException;

    /**
     * List the downloadable files of a torrent.
     *
     * @return list<DebridFileDto> Empty when the torrent is not cached
     * @throws TorrentNotFoundException When the torrent has to be added to the account first
     * @throws TorrentNotReadyException When the torrent is known but not downloaded yet
     * @throws DebridException
     */
    abstract protected function fetchFiles(string $magnet, string $hash): array;

    /**
     * @throws DebridException
     */
    abstract protected function resolveLink(string $magnet, string $hash, string $path): string;

    /**
     * The files of a torrent, reusing a recent listing when there is one.
     *
     * @return list<DebridFileDto>
     * @throws DebridException
     */
    final protected function files(string $magnet, string $hash): array
    {
        $files = $this->listings->get($hash);
        if ($files !== null) {
            return $files;
        }

        $files = $this->fetchFiles($magnet, $hash);
        if ($files !== []) {
            $this->listings->set($hash, $files);
        }

        return $files;
    }

    /**
     * @param iterable<DebridFileDto> $files
     * @throws FileNotFoundException
     */
    final protected function requireFile(iterable $files, string $path): DebridFileDto
    {
        return PathMatcher::find($files, $path)
            ?? throw new FileNotFoundException("File with path '{$path}' not found in torrent");
    }

    final protected function token(): string
    {
        return $this->token ?? throw new RuntimeException('You must set the token before calling this method');
    }

    final protected function pause(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            ($this->sleeper)($milliseconds);
        }
    }

    /**
     * Send a request and return the decoded JSON body.
     *
     * @param array<string, mixed> $options Guzzle request options
     * @return array<array-key, mixed>
     * @throws DebridException
     */
    final protected function request(string $method, string $uri, array $options = []): array
    {
        $token = $this->token();

        $options = $this->authorize($options, $token);
        $options[RequestOptions::HEADERS] = ['Accept' => 'application/json']
            + (is_array($options[RequestOptions::HEADERS] ?? null) ? $options[RequestOptions::HEADERS] : []);
        // Error responses carry the provider's own error details: read them instead of letting Guzzle throw.
        $options[RequestOptions::HTTP_ERRORS] = false;

        try {
            $response = $this->http->request($method, $this->baseUrl() . ltrim($uri, '/'), $options);
        } catch (GuzzleException $exception) {
            // Not chained as "previous": the original message and request can contain the token.
            throw new DebridException(
                $this->redact("{$this->name()} request failed: {$exception->getMessage()}", $token),
            );
        }

        $status = $response->getStatusCode();
        $data = $this->decode((string) $response->getBody(), $status);

        $failure = $this->failure($status, $data);
        if ($failure !== null) {
            throw $failure;
        }

        return $data;
    }

    /**
     * Build the exception for a failed API call.
     *
     * @param class-string<DebridException>|null $class Exception to use; picked from the HTTP status when null
     */
    final protected function error(
        string $message,
        int $status,
        ?string $code = null,
        ?string $class = null,
    ): DebridException {
        $class ??= match ($status) {
            401, 403 => AuthenticationException::class,
            429 => RateLimitException::class,
            default => DebridException::class,
        };

        if ($message === '') {
            $message = "{$this->name()} API error (HTTP {$status})";
        }

        return new $class($message, $status, null, $code);
    }

    /**
     * @return array<array-key, mixed>
     * @throws DebridException
     */
    private function decode(string $body, int $status): array
    {
        if (trim($body) === '') {
            if ($status >= 400) {
                throw $this->error("{$this->name()} returned HTTP {$status} with an empty response", $status);
            }

            return [];
        }

        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }

        if (!is_array($data)) {
            throw $this->error("{$this->name()} returned HTTP {$status} with an invalid JSON response", $status);
        }

        return $data;
    }

    private function redact(string $message, string $token): string
    {
        return str_replace([$token, rawurlencode($token)], '***', $message);
    }
}
