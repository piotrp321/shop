<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

/**
 * Redis failed while the lock of a rate limit was taken (RateLimitLock) or before, at the connection (RateLimitRedis);
 * both logged it. The limiter does not call its counter and the request passes without a limit (RateLimitSubscriber).
 */
final class RateLimitLockUnavailable extends \RuntimeException
{
    public function __construct(\Throwable $previous, string $message = 'The lock of the rate limit cannot be taken.')
    {
        parent::__construct($message, 0, $previous);
    }

    /** The connection failed: the message keeps its cause, which rate-limit:check prints. */
    public static function noConnection(\Throwable $previous): self
    {
        return new self($previous, 'No connection to the Redis of the rate limiters: '.$previous->getMessage());
    }
}
