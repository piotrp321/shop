<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Shared\Domain\Exception\Unavailable;

/**
 * Keycloak did not answer, or answered what the staff module does not expect: a 503 without detail; the message (the
 * request and the status, never a credential) stays in the log.
 */
final class StaffDirectoryUnavailable extends \RuntimeException implements Unavailable
{
}
