<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

final readonly class EffectivePermissionResponse
{
    /**
     * @param list<PermissionSourceResponse> $sources
     */
    public function __construct(
        public string $key,
        public array $sources,
    ) {
    }
}
