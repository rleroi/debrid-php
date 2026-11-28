<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Mappers;

use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Support\Arr;

final class PremiumizeMapper implements MapperInterface
{
    public function mapFiles(array $response): array
    {
        if (Arr::string($response, 'status') !== 'success') {
            return [];
        }

        return array_map($this->mapFile(...), Arr::rows($response, 'content'));
    }

    /**
     * Premiumize file format: {'path': 'Torrent/file', 'size': size, 'link': url, 'stream_link': url}
     */
    public function mapFile(array $fileData): DebridFileDto
    {
        return new DebridFileDto(
            path: $this->stripRootFolder(Arr::string($fileData, 'path') ?? ''),
            size: Arr::int($fileData, 'size') ?? 0,
            data: $fileData,
        );
    }

    /**
     * Strip the root folder from the path to keep consistency with other clients
     * So "SomeTorrent/file.mp4" becomes "file.mp4"
     */
    private function stripRootFolder(string $path): string
    {
        $separator = strpos($path, '/');

        return $separator === false ? $path : substr($path, $separator + 1);
    }
}
