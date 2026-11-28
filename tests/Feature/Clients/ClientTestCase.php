<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Feature\Clients;

use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Runs a provider client against canned API responses and records what it sent.
 */
abstract class ClientTestCase extends TestCase
{
    protected const TOKEN = 'secret-token';
    protected const HASH = 'c9e15763f722f23e98a29decdfae341b98d53056';
    protected const MAGNET = 'magnet:?xt=urn:btih:C9E15763F722F23E98A29DECDFAE341B98D53056&dn=Example';

    /** @var list<RequestInterface> */
    protected array $requests = [];

    /** @var list<int> Milliseconds the client asked to wait */
    protected array $sleeps = [];

    protected function setUp(): void
    {
        $this->requests = [];
        $this->sleeps = [];
    }

    protected function http(Response|Throwable ...$responses): GuzzleClient
    {
        $stack = HandlerStack::create(new MockHandler(array_values($responses)));
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));

        return new GuzzleClient(['handler' => $stack]);
    }

    /**
     * @return Closure(int): void
     */
    protected function sleeper(): Closure
    {
        return function (int $milliseconds): void {
            $this->sleeps[] = $milliseconds;
        };
    }

    /**
     * @param array<array-key, mixed> $body
     */
    protected static function json(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    protected function assertRequest(int $index, string $method, string $url): RequestInterface
    {
        $this->assertArrayHasKey($index, $this->requests, "Request #{$index} was not sent");
        $request = $this->requests[$index];

        $this->assertSame($method, $request->getMethod());
        $this->assertSame($url, (string) $request->getUri()->withQuery(''));

        return $request;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function query(RequestInterface $request): array
    {
        parse_str($request->getUri()->getQuery(), $query);

        return $query;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function form(RequestInterface $request): array
    {
        parse_str((string) $request->getBody(), $form);

        return $form;
    }
}
