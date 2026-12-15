<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class DeliveryMethodController
{
    public function __construct(private DeliveryMethodResponder $responder)
    {
    }

    #[Route('/api/v1/admin/delivery-methods/{id}', name: 'delivery_method', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getDeliveryMethod',
        summary: 'A delivery method',
        description: 'Requires the `system.delivery_methods.manage` permission.',
        tags: ['Delivery'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Delivery method id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The method.', content: new OA\JsonContent(ref: new Model(type: DeliveryMethodResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `system.delivery_methods.manage` permission (problem details).'),
            new ProblemResponse(404, 'No such method, also an id that is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::SYSTEM_DELIVERY_METHODS_MANAGE)]
    public function __invoke(string $id): JsonResponse
    {
        return $this->responder->respond($id);
    }
}
