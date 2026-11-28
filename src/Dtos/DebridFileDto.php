<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Dtos;

/**
 * Represents a file from a debrid service
 */
final class DebridFileDto
{
    private const SIZE_UNITS = ['B', 'KB', 'MB', 'GB', 'TB'];

    /**
     * @param string $path Path of the file inside the torrent
     * @param int $size Size in bytes
     * @param array<array-key, mixed> $data Raw file data as returned by the provider
     */
    public function __construct(
        public readonly string $path,
        public readonly int $size,
        public readonly array $data,
    ) {
    }

    /**
     * Get the filename without directory path
     */
    public function getFilename(): string
    {
        return basename($this->path);
    }

    /**
     * Get the file extension
     */
    public function getExtension(): string
    {
        return pathinfo($this->path, PATHINFO_EXTENSION);
    }

    /**
     * Get human-readable file size
     */
    public function getFormattedSize(): string
    {
        $bytes = (float) $this->size;
        $unit = 0;
        while ($bytes >= 1024 && $unit < count(self::SIZE_UNITS) - 1) {
            $bytes /= 1024;
            $unit++;
        }

        return round($bytes, 2) . ' ' . self::SIZE_UNITS[$unit];
    }
}
