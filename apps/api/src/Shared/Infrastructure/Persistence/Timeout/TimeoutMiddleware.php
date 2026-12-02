<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Timeout;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Sets the time limits of {@see DatabaseTimeouts} on the connections of the application and, for a web request
 * (`%kernel.runtime_mode.web%`), makes them persistent: see {@see TimeoutDriver}.
 */
#[AsMiddleware]
final readonly class TimeoutMiddleware implements Middleware
{
    public function __construct(
        private DatabaseTimeouts $timeouts,
        private bool $web = false,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function wrap(Driver $driver): Driver
    {
        return new TimeoutDriver($driver, $this->timeouts, $this->web, $this->logger);
    }
}
