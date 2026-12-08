<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use Psr\Log\LoggerInterface;

/**
 * The log of the security operations on the staff accounts (docs/features/admin-totp/spec.md, T10): who, what, to which
 * account and with what result, one record per operation and never a credential. A failure is a warning, not an error:
 * its 503 is already an event of the HTTP channel of Sentry.
 */
final readonly class StaffSecurityLog
{
    public const string MESSAGE = 'staff_security_operation';

    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Runs the operation and logs its result; a failure is logged and thrown on.
     *
     * @param \Closure(): void $run
     */
    public function record(string $actor, string $operation, ?string $target, \Closure $run): void
    {
        $context = ['actor' => $actor, 'operation' => $operation, 'target' => $target];
        try {
            $run();
        } catch (\Throwable $e) {
            $this->logger->warning(self::MESSAGE, [...$context, 'result' => 'failed']);

            throw $e;
        }
        $this->logger->info(self::MESSAGE, [...$context, 'result' => 'done']);
    }
}
