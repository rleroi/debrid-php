<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Exceptions;

use Exception;
use Throwable;

/**
 * Base exception class for all debrid-related errors.
 *
 * This is the parent class for all specific debrid exceptions.
 * Catch this to handle any debrid-related error, or catch specific
 * exception types for more targeted error handling.
 *
 * The exception code is the HTTP status of the failed API call (0 when the
 * error did not come from an HTTP response).
 *
 * @see AuthenticationException
 * @see TorrentNotFoundException
 * @see FileNotFoundException
 * @see TorrentNotReadyException
 * @see InvalidMagnetException
 * @see RateLimitException
 */
class DebridException extends Exception
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $errorCode = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * The provider's own error code (e.g. "BAD_TOKEN"), when it sent one.
     */
    final public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
}
