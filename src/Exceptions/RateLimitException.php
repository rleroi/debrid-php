<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Exceptions;

/**
 * The provider rejected the request because too many requests were made.
 */
final class RateLimitException extends DebridException
{
}
