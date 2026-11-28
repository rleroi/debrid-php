<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RLeroi\Debrid\Exceptions\InvalidMagnetException;
use RLeroi\Debrid\Support\Magnet;

final class MagnetTest extends TestCase
{
    private const HASH = 'c9e15763f722f23e98a29decdfae341b98d53056';

    /**
     * @return array<string, array{string}>
     */
    public static function magnets(): array
    {
        return [
            'hex hash' => ['magnet:?xt=urn:btih:' . self::HASH . '&dn=Example'],
            'uppercase hex hash' => ['magnet:?xt=urn:btih:' . strtoupper(self::HASH)],
            'base32 hash' => ['magnet:?xt=urn:btih:ZHQVOY7XELZD5GFCTXWN7LRUDOMNKMCW&tr=udp://tracker'],
            'bare hash' => [' ' . strtoupper(self::HASH) . ' '],
            'hash after other parameters' => ['magnet:?dn=Example&xt=urn:btih:' . self::HASH],
        ];
    }

    #[DataProvider('magnets')]
    public function testExtractsTheLowercaseHexHash(string $magnet): void
    {
        $this->assertSame(self::HASH, Magnet::hash($magnet));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidMagnets(): array
    {
        return [
            'empty' => [''],
            'no hash' => ['magnet:?dn=Example'],
            'short hash' => ['magnet:?xt=urn:btih:c9e15763f722'],
            'too long hash' => ['magnet:?xt=urn:btih:' . self::HASH . 'ab'],
            'v2 hash only' => ['magnet:?xt=urn:btmh:1220' . str_repeat('a', 64)],
        ];
    }

    #[DataProvider('invalidMagnets')]
    public function testRejectsInputWithoutAHash(string $magnet): void
    {
        $this->expectException(InvalidMagnetException::class);
        $this->expectExceptionMessage('Invalid magnet link: Could not extract hash');

        Magnet::hash($magnet);
    }

    public function testUriKeepsAMagnetLinkAsIs(): void
    {
        $magnet = 'magnet:?xt=urn:btih:' . strtoupper(self::HASH) . '&dn=Example';

        $this->assertSame($magnet, Magnet::uri("  {$magnet}  "));
    }

    public function testUriTurnsABareHashIntoAMagnetLink(): void
    {
        $this->assertSame('magnet:?xt=urn:btih:' . self::HASH, Magnet::uri(strtoupper(self::HASH)));
    }
}
