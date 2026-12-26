<?php

declare(strict_types=1);

namespace App\Services\Channels;

use RuntimeException;

/**
 * Exception thrown when a queued channel job encounters a verified permanent,
 * non-recoverable failure (e.g., deleted integration, invalid immutable job structure,
 * missing target entity) so remaining retry attempts are not wasted.
 */
class PermanentChannelException extends RuntimeException
{
}
