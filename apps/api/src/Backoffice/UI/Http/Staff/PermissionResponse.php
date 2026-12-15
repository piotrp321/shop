<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A permission of the catalog.')]
final readonly class PermissionResponse
{
    /**
     * @param list<string> $requires
     */
    public function __construct(
        #[OA\Property(example: 'orders.cancel')]
        public string $key,
        #[OA\Property(example: 'Anulowanie zamówień')]
        public string $label,
        public string $description,
        #[OA\Property(description: 'Keys the permission requires directly; a stored set holds them too.', type: 'array', items: new OA\Items(type: 'string'))]
        public array $requires,
    ) {
    }
}
