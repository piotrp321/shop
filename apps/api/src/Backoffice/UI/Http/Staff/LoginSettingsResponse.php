<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Query\LoginSettings;

final readonly class LoginSettingsResponse
{
    public function __construct(
        public bool $totpRequired,
    ) {
    }

    public static function of(LoginSettings $settings): self
    {
        return new self($settings->totpRequired);
    }
}
