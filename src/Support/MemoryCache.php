<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Support;

use Closure;
use RLeroi\Debrid\Dtos\DebridFileDto;

/**
 * Short-lived, per-instance cache of file listings.
 *
 * It only removes repeated lookups inside one flow, such as
 * getCachedFiles() followed by getLink(); it is not a persistent cache.
 *
 * @internal
 */
final class MemoryCache
{
    private const MAX_ENTRIES = 256;

    /** @var array<string, array{expires: int, files: list<DebridFileDto>}> */
    private array $entries = [];

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param (Closure(): int)|null $clock Returns the current unix timestamp
     */
    public function __construct(private readonly int $ttlSeconds = 60, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @return list<DebridFileDto>|null
     */
    public function get(string $key): ?array
    {
        $entry = $this->entries[$key] ?? null;
        if ($entry === null) {
            return null;
        }

        if ($entry['expires'] <= ($this->clock)()) {
            unset($this->entries[$key]);

            return null;
        }

        return $entry['files'];
    }

    /**
     * @param list<DebridFileDto> $files
     */
    public function set(string $key, array $files): void
    {
        $now = ($this->clock)();
        if (count($this->entries) >= self::MAX_ENTRIES) {
            $this->entries = array_filter(
                $this->entries,
                static fn (array $entry): bool => $entry['expires'] > $now,
            );
        }

        if (count($this->entries) >= self::MAX_ENTRIES) {
            $this->entries = [];
        }

        $this->entries[$key] = ['expires' => $now + $this->ttlSeconds, 'files' => $files];
    }

    public function forget(string $key): void
    {
        unset($this->entries[$key]);
    }

    public function flush(): void
    {
        $this->entries = [];
    }
}
