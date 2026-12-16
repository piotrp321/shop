<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

/**
 * The first step of a creation, in a transaction of its own before any call to Keycloak
 * (docs/features/staff-admin/spec.md, "Zakładanie konta"): checks the request and writes the marker of the creation,
 * which stays when a later step fails. CreateStaffAccount follows it.
 */
final readonly class StartStaffAccountCreation
{
    public function __construct(
        public CreateStaffAccount $creation,
    ) {
    }
}
