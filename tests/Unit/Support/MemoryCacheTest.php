<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Support\MemoryCache;

final class MemoryCacheTest extends TestCase
{
    private int $now = 1000;

    public function testReturnsWhatWasStored(): void
    {
        $cache = $this->cache();
        $files = [new DebridFileDto('file.mkv', 1, [])];

        $cache->set('hash', $files);

        $this->assertSame($files, $cache->get('hash'));
        $this->assertNull($cache->get('other'));
    }

    public function testEntriesExpire(): void
    {
        $cache = $this->cache();
        $cache->set('hash', [new DebridFileDto('file.mkv', 1, [])]);

        $this->now += 59;
        $this->assertNotNull($cache->get('hash'));

        $this->now += 1;
        $this->assertNull($cache->get('hash'));
    }

    public function testForgetAndFlush(): void
    {
        $cache = $this->cache();
        $cache->set('a', []);
        $cache->set('b', []);
        $cache->set('c', []);

        $cache->forget('a');
        $this->assertNull($cache->get('a'));
        $this->assertSame([], $cache->get('b'));

        $cache->flush();
        $this->assertNull($cache->get('b'));
        $this->assertNull($cache->get('c'));
    }

    public function testDoesNotGrowWithoutBounds(): void
    {
        $cache = $this->cache();
        for ($i = 0; $i < 300; $i++) {
            $cache->set("hash-{$i}", []);
        }

        $this->assertNull($cache->get('hash-0'));
        $this->assertSame([], $cache->get('hash-299'));
    }

    private function cache(): MemoryCache
    {
        return new MemoryCache(60, fn (): int => $this->now);
    }
}
