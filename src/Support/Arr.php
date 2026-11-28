<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Support;

/**
 * Type-safe readers for decoded JSON payloads.
 *
 * @internal
 */
final class Arr
{
    /**
     * @param array<array-key, mixed> $data
     */
    public static function get(array $data, int|string ...$path): mixed
    {
        $value = $data;
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return $value;
    }

    /**
     * Non-empty string (numbers are cast), or null.
     *
     * @param array<array-key, mixed> $data
     */
    public static function string(array $data, int|string ...$path): ?string
    {
        $value = self::get($data, ...$path);
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function int(array $data, int|string ...$path): ?int
    {
        $value = self::get($data, ...$path);

        return match (true) {
            is_int($value) => $value,
            is_bool($value) => (int) $value,
            is_float($value), is_string($value) && is_numeric($value) => (int) $value,
            default => null,
        };
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function bool(array $data, int|string ...$path): bool
    {
        $value = self::get($data, ...$path);

        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function array(array $data, int|string ...$path): array
    {
        $value = self::get($data, ...$path);

        return is_array($value) ? $value : [];
    }

    /**
     * The array members of a (possibly keyed) collection.
     *
     * @param array<array-key, mixed> $data
     * @return list<array<array-key, mixed>>
     */
    public static function rows(array $data, int|string ...$path): array
    {
        $rows = [];
        foreach (self::array($data, ...$path) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
