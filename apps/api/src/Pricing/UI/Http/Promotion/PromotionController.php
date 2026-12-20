<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Backoffice\Application\Security\PermissionCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class PromotionController
{
    public function __construct(private PromotionResponder $responder)
    {
    }

    #[Route('/api/v1/admin/promotions/{id}', name: 'pricing_promotion', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::MARKETING_PROMOTIONS_MANAGE)]
    public function __invoke(string $id): JsonResponse
    {
        return $this->responder->respond($id);
    }
}
