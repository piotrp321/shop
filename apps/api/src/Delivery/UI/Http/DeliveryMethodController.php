<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class DeliveryMethodController
{
    public function __construct(private DeliveryMethodResponder $responder)
    {
    }

    #[Route('/api/v1/admin/delivery-methods/{id}', name: 'delivery_method', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::SYSTEM_DELIVERY_METHODS_MANAGE)]
    public function __invoke(string $id): JsonResponse
    {
        return $this->responder->respond($id);
    }
}
