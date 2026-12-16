<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

/**
 * A cursor the API did not hand out: a 400 at `after`.
 */
final class InvalidAuditEntryCursor extends \RuntimeException
{
}
