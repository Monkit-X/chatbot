<?php

declare(strict_types=1);

namespace App\Services\Channels;

use RuntimeException;

/**
 * Exception thrown by channel workers/handlers when a provider indicates transient backoff (e.g. HTTP 429 Retry-After).
 */
class RetryableChannelException extends RuntimeException
{
    private ?int $retryAfterSeconds;

    public function __construct(string $message, ?int $retryAfterSeconds = null, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->retryAfterSeconds = $retryAfterSeconds;
    }

    public function getRetryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }
}
