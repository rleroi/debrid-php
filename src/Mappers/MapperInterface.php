<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Mappers;

use RLeroi\Debrid\Dtos\DebridFileDto;

interface MapperInterface
{
    /**
     * Map API response to DebridFile array
     *
     * @param array<array-key, mixed> $response
     * @return list<DebridFileDto>
     */
    public function mapFiles(array $response): array;

    /**
     * Map single file from API response
     *
     * @param array<array-key, mixed> $fileData
     */
    public function mapFile(array $fileData): DebridFileDto;
}
