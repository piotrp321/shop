<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Port\LoginPolicy;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetLoginSettingsHandler
{
    public function __construct(
        private LoginPolicy $policy,
    ) {
    }

    public function __invoke(GetLoginSettings $query): LoginSettings
    {
        return new LoginSettings($this->policy->totpRequired());
    }
}
