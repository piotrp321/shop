<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

final readonly class StaffRoleRefResponse
{
    public function __construct(
        public string $id,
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
