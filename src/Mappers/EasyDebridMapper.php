<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Mappers;

use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Support\Arr;

final class EasyDebridMapper implements MapperInterface
{
    /**
     * Maps the files of a link/lookupdetails response ({result: [{cached, files}]})
     * or of a link/generate response ({files}).
     */
    public function mapFiles(array $response): array
    {
        $files = array_key_exists('result', $response)
            ? Arr::rows($response, 'result', 0, 'files')
            : Arr::rows($response, 'files');

        return array_map($this->mapFile(...), $files);
    }

    /**
     * EasyDebrid file formats:
     * - lookupdetails: {'name': 'file.mkv', 'folder': 'Torrent/Sub', 'size': size}
     * - generate: {'filename': 'file.mkv', 'directory': ['Torrent', 'Sub'], 'size': size, 'url': url}
     */
    public function mapFile(array $fileData): DebridFileDto
    {
        $folders = array_key_exists('directory', $fileData)
            ? array_filter(Arr::array($fileData, 'directory'), is_string(...))
            : [Arr::string($fileData, 'folder') ?? ''];
        $name = Arr::string($fileData, 'filename') ?? Arr::string($fileData, 'name') ?? '';

        $segments = array_filter(
            array_map(static fn (string $segment): string => trim($segment, '/'), [...$folders, $name]),
            static fn (string $segment): bool => $segment !== '',
        );

        return new DebridFileDto(
            path: implode('/', $segments),
            size: Arr::int($fileData, 'size') ?? 0,
            data: $fileData,
        );
    }
}
