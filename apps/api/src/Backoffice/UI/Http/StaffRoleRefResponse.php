<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A role of a staff member.')]
final readonly class StaffRoleRefResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(example: 'Obsługa klienta')]
        public string $name,
    ) {
    }

    /**
     * @param array<string, string> $roles id => name, in the order to keep
     *
     * @return list<self>
     */
    public static function list(array $roles): array
    {
        $list = [];
        foreach ($roles as $id => $name) {
            $list[] = new self((string) $id, $name);
        }

        return $list;
    }
}
