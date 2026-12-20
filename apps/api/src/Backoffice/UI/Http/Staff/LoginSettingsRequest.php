<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class LoginSettingsRequest
{
    public const string TOTP_REQUIRED = 'Podaj, czy TOTP jest wymagane: true albo false.';

    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::TOTP_REQUIRED),
            new Assert\Type('bool', message: self::TOTP_REQUIRED),
        ])]
        public mixed $totpRequired,
    ) {
    }
}
