<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Mappers;

use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Support\Arr;

final class DebridLinkMapper implements MapperInterface
{
    /**
     * Maps the files of a seedbox torrent (an entry of seedbox/list, or the value of seedbox/add).
     */
    public function mapFiles(array $response): array
    {
        return array_map($this->mapFile(...), Arr::rows($response, 'files'));
    }

    /**
     * Debrid-Link file format:
     * {'id': 'abc', 'name': 'filename', 'size': size, 'downloadUrl': url, 'downloadPercent': 100}
     */
    public function mapFile(array $fileData): DebridFileDto
    {
        return new DebridFileDto(
            path: ltrim(Arr::string($fileData, 'name') ?? '', '/'),
            size: Arr::int($fileData, 'size') ?? 0,
            data: $fileData,
        );
    }
}
