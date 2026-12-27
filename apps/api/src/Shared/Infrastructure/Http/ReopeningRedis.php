<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

/**
 * The connection of RateLimitRedis, which outlives a request (worker mode of FrankenPHP) and a message (Messenger). After
 * a failure in the middle of a command phpredis 6.4.0 marks the object as failed and refuses every later command, also
 * when Redis is back; only reconnect() ends that. The reset of the services, before the next request and after a message,
 * opens such a connection again, so an outage of Redis turns the limits off only as long as it lasts
 * (docs/features/api-runtime/spec.md, R4). A working connection is left alone.
 *
 * @method bool reconnect() of phpredis 6.4.0, not in the stubs of PHPStan yet
 */
final class ReopeningRedis extends \Redis
{
    /** Called by the reset of the services (tag kernel.reset, config/packages/lock.yaml); reset() of phpredis is a command of Redis. */
    public function reopen(): void
    {
        if ($this->isConnected()) {
            return;
        }
        try {
            // Silenced: a host name that does not resolve is also a PHP warning, which the error handler of the debug mode
            // throws, here outside the error handling of the kernel.
            @$this->reconnect();
        } catch (\Exception) {
            // Redis is still down: the next command fails at once and its caller logs it (fail open); the next reset tries again.
        }
    }
}
