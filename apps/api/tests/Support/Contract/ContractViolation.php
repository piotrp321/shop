<?php

declare(strict_types=1);

namespace App\Tests\Support\Contract;

use PHPUnit\Framework\AssertionFailedError;

/** An answer or a request of a test that breaks the OpenAPI document: a failure of the test that sent it. */
final class ContractViolation extends AssertionFailedError
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
