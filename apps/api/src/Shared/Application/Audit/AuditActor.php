<?php

declare(strict_types=1);

namespace App\Shared\Application\Audit;

/**
 * Who did an audited operation: a staff member (the `sub` of their token and their name at that moment) or the system
 * (a console command, a worker without a staff member behind it).
 */
final readonly class AuditActor
{
    public const string STAFF = 'staff';
    public const string SYSTEM = 'system';

    private function __construct(
        public string $type,
        public ?string $id,
        public string $name,
        public bool $superAdmin,
    ) {
    }

    public static function staff(string $id, string $name, bool $superAdmin = false): self
    {
        return new self(self::STAFF, $id, $name, $superAdmin);
    }

    public static function system(string $name = 'system'): self
    {
        return new self(self::SYSTEM, null, $name, false);
    }
}
