<?php

declare(strict_types=1);

namespace App\Configuration\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class ShopSettingsController
{
    public function __construct(private ShopSettingsResponder $responder)
    {
    }

    #[Route('/api/v1/admin/shop-settings', name: 'configuration_shop_settings', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::SYSTEM_SHOP_SETTINGS_MANAGE)]
    public function __invoke(): JsonResponse
    {
        return $this->responder->respond();
    }
}
