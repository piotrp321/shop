<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class PromotionController
{
    public function __construct(private PromotionResponder $responder)
    {
    }

    #[Route('/api/v1/admin/promotions/{id}', name: 'pricing_promotion', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getPromotion',
        summary: 'A promotion',
        description: 'A promotion with its variants (product, name and label from the catalog) and their catalog and promotional '
            .'prices. Only an administrator and marketing may read it.',
        tags: ['Pricing'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Promotion id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The promotion.', content: new OA\JsonContent(ref: new Model(type: PromotionResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member may not read promotions (problem details).'),
            new ProblemResponse(404, 'No such promotion, also an id that is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PromotionAttributes::MANAGE_PROMOTIONS)]
    public function __invoke(string $id): JsonResponse
    {
        return $this->responder->respond($id);
    }
}
