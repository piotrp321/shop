<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'The staff member who gets the role.', required: ['staffId'])]
final readonly class RoleMemberRequest
{
    public const string STAFF_ID = 'Wskaż pracownika.';

    public function __construct(
        #[OA\Property(type: 'string', format: 'uuid', description: 'The id of the staff account (`GET /staff`); an unknown one is a 404.')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::STAFF_ID),
            new Assert\Type('string', message: self::STAFF_ID),
            new Assert\Uuid(message: self::STAFF_ID, strict: true),
        ])]
        public mixed $staffId,
    ) {
    }

    public function staffId(): string
    {
        \assert(\is_string($this->staffId));

        return $this->staffId;
    }
}
