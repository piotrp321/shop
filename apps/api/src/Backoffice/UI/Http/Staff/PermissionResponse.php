<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

final readonly class PermissionResponse
{
    /**
     * @param list<string> $requires
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $description,
        public array $requires,
    ) {
    }
}
