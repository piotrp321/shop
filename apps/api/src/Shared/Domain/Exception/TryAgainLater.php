<?php

declare(strict_types=1);

namespace App\Shared\Domain\Exception;

/**
 * The operation was refused for lack of room, not for a fault of the request or of a dependency: a retry after the given
 * time may succeed. The HTTP layer renders it as a 503 with `Retry-After` and, unlike a bare {@see Unavailable}, with the
 * message as `detail`, so the message is written for the client in Polish and holds no internal data.
 */
interface TryAgainLater extends Unavailable
{
    /**
     * @return positive-int seconds to wait before the next attempt
     */
    public function retryAfterSeconds(): int;
}
