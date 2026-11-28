<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Exceptions;

/**
 * The torrent is known but not cached or not finished downloading yet.
 */
final class TorrentNotReadyException extends DebridException
{
}
