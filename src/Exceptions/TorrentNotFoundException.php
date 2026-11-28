<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Exceptions;

/**
 * The torrent is not in the account (add it first with addMagnet()).
 */
final class TorrentNotFoundException extends DebridException
{
}
