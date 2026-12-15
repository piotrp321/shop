<?php

declare(strict_types=1);

namespace App\Tests\Support\Security;

use App\Backoffice\Application\Security\StaffPermissionSet;
use App\Backoffice\Application\Security\StaffPermissionsSource;

/**
 * Gives one set of permissions and records whom it was asked about.
 */
final class RecordingStaffPermissionsSource implements StaffPermissionsSource
{
    /** @var list<string> */
    public array $asked = [];

    public function __construct(private readonly StaffPermissionSet $set)
    {
    }

    public function of(string $staffId): StaffPermissionSet
    {
        $this->asked[] = $staffId;

        return $this->set;
    }

    public function ofMany(array $staffIds): array
    {
        return array_map(fn (string $staffId): StaffPermissionSet => $this->of($staffId), array_combine($staffIds, $staffIds));
    }
}
