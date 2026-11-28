<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Mappers;

use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Support\Arr;
use RLeroi\Debrid\Support\PathMatcher;

final class TorBoxMapper implements MapperInterface
{
    public function mapFiles(array $response): array
    {
        $files = [];
        foreach ($this->torrentRows(Arr::array($response, 'data')) as $torrentRow) {
            foreach (Arr::rows($torrentRow, 'files') as $file) {
                $files[] = $this->mapFile($file);
            }
        }

        return $files;
    }

    /**
     * TorBox file format:
     *   "id": 0,
     *   "name": "Severance Season 1 Mp4 1080p/Severance S01E01.mp4",
     *   "size": 1392569476,
     *   "opensubtitles_hash": "56937691104d636a",
     *   "short_name": "Severance S01E01.mp4",
     *   "mimetype": "video/mp4"
     */
    public function mapFile(array $fileData): DebridFileDto
    {
        return new DebridFileDto(
            // The same file can be listed with different whitespace per endpoint.
            path: PathMatcher::normalize(Arr::string($fileData, 'name') ?? ''),
            size: Arr::int($fileData, 'size') ?? 0,
            data: $fileData,
        );
    }

    /**
     * TorBox wraps torrents differently per endpoint:
     * - checkcached returns a list (format=list) or a hash => torrent object (format=object).
     * - mylist returns a list, or a single torrent object when an id is given.
     *
     * @param array<array-key, mixed> $data
     * @return list<array<array-key, mixed>>
     */
    private function torrentRows(array $data): array
    {
        $isSingleTorrent = !array_is_list($data) && (array_key_exists('files', $data) || isset($data['hash']));

        return $isSingleTorrent ? [$data] : Arr::rows($data);
    }
}
