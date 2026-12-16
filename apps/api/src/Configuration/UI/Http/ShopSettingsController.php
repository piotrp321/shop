<?php

declare(strict_types=1);

namespace App\Configuration\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class ShopSettingsController
{
    public function __construct(private ShopSettingsResponder $responder)
    {
    }

    #[Route('/api/v1/admin/shop-settings', name: 'configuration_shop_settings', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getShopSettings',
        summary: 'The business settings of the shop',
        description: 'Requires the `system.shop_settings.manage` permission.',
        tags: ['Configuration'],
        responses: [
            new OA\Response(response: 200, description: 'The settings.', content: new OA\JsonContent(ref: new Model(type: ShopSettingsResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `system.shop_settings.manage` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::SYSTEM_SHOP_SETTINGS_MANAGE)]
    public function __invoke(): JsonResponse
    {
        return $this->responder->respond();
    }
}
