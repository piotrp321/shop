<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\DiscountCode;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class DiscountCodeController
{
    public function __construct(private DiscountCodeResponder $responder)
    {
    }

    #[Route('/api/v1/admin/discount-codes/{id}', name: 'pricing_discount_code', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getDiscountCode',
        summary: 'A discount code',
        description: 'A discount code with its status at the time of the server and the number of its active usages. Requires the '
            .'`marketing.discount_codes.manage` permission.',
        tags: ['Pricing'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Discount code id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The discount code.', content: new OA\JsonContent(ref: new Model(type: DiscountCodeResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `marketing.discount_codes.manage` permission (problem details).'),
            new ProblemResponse(404, 'No such discount code, also an id that is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::MARKETING_DISCOUNT_CODES_MANAGE)]
    public function __invoke(string $id): JsonResponse
    {
        return $this->responder->respond($id);
    }
}
