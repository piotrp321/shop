<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\RoleView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'Every role, by name without regard to case.')]
final readonly class RoleListResponse
{
    /**
     * @param list<RoleResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: RoleResponse::class)))]
        public array $items,
    ) {
    }

    /**
     * @param list<RoleView> $roles
     */
    public static function of(array $roles): self
    {
        return new self(array_map(RoleResponse::of(...), $roles));
    }
}
