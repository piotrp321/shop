<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Query\LoginSettings;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The login of the staff to the panel.')]
final readonly class LoginSettingsResponse
{
    public function __construct(
        #[OA\Property(description: 'Every staff account but an exempt one logs in with a one-time code (TOTP); false: none does, and the credentials stay.')]
        public bool $totpRequired,
    ) {
    }

    public static function of(LoginSettings $settings): self
    {
        return new self($settings->totpRequired);
    }
}
