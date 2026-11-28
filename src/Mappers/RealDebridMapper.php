<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Mappers;

use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Support\Arr;

final class RealDebridMapper implements MapperInterface
{
    /**
     * Maps a torrents/info response to the files that were selected for download.
     *
     * Real-Debrid lists one hoster link per selected file, in file order. That
     * link is added to the file data under "link" (absent when the links do not
     * line up with the files, e.g. when the torrent was packed into an archive).
     */
    public function mapFiles(array $response): array
    {
        $selected = array_values(array_filter(
            Arr::rows($response, 'files'),
            static fn (array $file): bool => Arr::int($file, 'selected') !== 0,
        ));
        $links = array_values(array_filter(Arr::array($response, 'links'), is_string(...)));
        $hasLinkPerFile = count($links) === count($selected);

        $files = [];
        foreach ($selected as $index => $file) {
            if ($hasLinkPerFile) {
                $file['link'] = $links[$index];
            }

            $files[] = $this->mapFile($file);
        }

        return $files;
    }

    /**
     * Real-Debrid file format: {'id': 1, 'path': '/filename', 'bytes': size, 'selected': 1}
     */
    public function mapFile(array $fileData): DebridFileDto
    {
        return new DebridFileDto(
            path: ltrim(Arr::string($fileData, 'path') ?? '', '/'), // Remove leading slash for consistency
            size: Arr::int($fileData, 'bytes') ?? 0,
            data: $fileData,
        );
    }
}
