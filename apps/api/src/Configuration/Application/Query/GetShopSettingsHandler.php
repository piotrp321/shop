<?php

declare(strict_types=1);

namespace App\Configuration\Application\Query;

use App\Configuration\Domain\ShopSettingsRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetShopSettingsHandler
{
    public function __construct(private ShopSettingsRepository $settings)
    {
    }

    public function __invoke(GetShopSettings $query): ShopSettingsView
    {
        return ShopSettingsView::of($this->settings->get());
    }
}
