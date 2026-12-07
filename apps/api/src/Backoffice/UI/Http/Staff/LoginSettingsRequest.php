<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'The login of the staff to the panel.', required: ['totpRequired'])]
final readonly class LoginSettingsRequest
{
    public const string TOTP_REQUIRED = 'Podaj, czy TOTP jest wymagane: true albo false.';

    public function __construct(
        #[OA\Property(type: 'boolean', description: 'True ends every session of the staff, also the one of this request, before and after the change.', example: true)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::TOTP_REQUIRED),
            new Assert\Type('bool', message: self::TOTP_REQUIRED),
        ])]
        public mixed $totpRequired,
    ) {
    }
}
