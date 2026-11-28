<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Mappers;

use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Support\Arr;

final class AllDebridMapper implements MapperInterface
{
    /**
     * Maps the files tree of a magnet.
     *
     * Accepts the magnet/files response ({data: {magnets: [{id, files}]}}) and the
     * magnet/status response for a single magnet ({data: {magnets: {id, files}}}).
     */
    public function mapFiles(array $response): array
    {
        $magnet = Arr::array($response, 'data', 'magnets');
        if (array_is_list($magnet)) {
            $magnet = Arr::array($magnet, 0);
        }

        $nodes = Arr::rows($magnet, 'files');

        // A single top-level folder is the torrent's own folder: leave it out, like the other providers do.
        if (count($nodes) === 1 && is_array($nodes[0]['e'] ?? null)) {
            $nodes = Arr::rows($nodes[0], 'e');
        }

        return $this->flatten($nodes, '');
    }

    /**
     * AllDebrid file format: {'n': 'filename', 's': size, 'l': 'link'}
     */
    public function mapFile(array $fileData): DebridFileDto
    {
        return new DebridFileDto(
            path: Arr::string($fileData, 'n') ?? '',
            size: Arr::int($fileData, 's') ?? 0,
            data: $fileData,
        );
    }

    /**
     * Folders are nodes with an 'e' (entries) list instead of a size and link.
     *
     * @param list<array<array-key, mixed>> $nodes
     * @return list<DebridFileDto>
     */
    private function flatten(array $nodes, string $folder): array
    {
        $files = [];
        foreach ($nodes as $node) {
            $path = $folder . (Arr::string($node, 'n') ?? '');

            if (is_array($node['e'] ?? null)) {
                array_push($files, ...$this->flatten(Arr::rows($node, 'e'), $path . '/'));

                continue;
            }

            $files[] = new DebridFileDto(path: $path, size: Arr::int($node, 's') ?? 0, data: $node);
        }

        return $files;
    }
}
