<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Support;

use RLeroi\Debrid\Exceptions\InvalidMagnetException;

/**
 * Magnet link helpers.
 *
 * @internal
 */
final class Magnet
{
    private const BASE32_ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    /**
     * Extract the lowercase hex BitTorrent v1 info hash.
     *
     * Accepts magnet links with a hex or base32 encoded hash, or a bare hash.
     *
     * @throws InvalidMagnetException
     */
    public static function hash(string $magnet): string
    {
        $magnet = trim($magnet);

        if (preg_match('/^[a-f0-9]{40}$/i', $magnet) === 1) {
            return strtolower($magnet);
        }

        if (preg_match('/urn:btih:([a-f0-9]{40})(?![a-z0-9])/i', $magnet, $matches) === 1) {
            return strtolower($matches[1]);
        }

        if (preg_match('/urn:btih:([a-z2-7]{32})(?![a-z0-9])/i', $magnet, $matches) === 1) {
            return self::base32ToHex($matches[1]);
        }

        throw new InvalidMagnetException('Invalid magnet link: Could not extract hash');
    }

    /**
     * Normalise the input to a magnet URI (a bare hash becomes a minimal magnet link).
     *
     * @throws InvalidMagnetException
     */
    public static function uri(string $magnet): string
    {
        $magnet = trim($magnet);

        return str_starts_with(strtolower($magnet), 'magnet:')
            ? $magnet
            : 'magnet:?xt=urn:btih:' . self::hash($magnet);
    }

    private static function base32ToHex(string $encoded): string
    {
        $bits = '';
        foreach (str_split(strtolower($encoded)) as $character) {
            $bits .= str_pad(decbin((int) strpos(self::BASE32_ALPHABET, $character)), 5, '0', STR_PAD_LEFT);
        }

        $hex = '';
        foreach (str_split($bits, 4) as $nibble) {
            $hex .= dechex((int) bindec($nibble));
        }

        return $hex;
    }
}
