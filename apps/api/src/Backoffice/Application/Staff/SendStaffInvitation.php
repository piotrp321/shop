<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;

/**
 * Sends the staff account the e-mail of Keycloak with the link to set its password again.
 */
final readonly class SendStaffInvitation
{
    public function __construct(
        public AccessActor $actor,
        public string $staffId,
    ) {
    }
}
