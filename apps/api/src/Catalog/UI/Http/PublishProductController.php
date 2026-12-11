<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Catalog\Application\Command\PublishProduct;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class PublishProductController
{
    /** Attribute of ProductVoter (Infrastructure): the controller only knows its name. */
    private const string MANAGE_PRODUCTS = 'MANAGE_PRODUCTS';

    /** A UUID in any letter case; anything else matches no route (404), like an unknown product. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
        private readonly ProductViewResponder $responder,
    ) {
    }

    #[Route('/api/v1/admin/products/{id}/publish', name: 'catalog_publish_product', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'publishProduct',
        summary: 'Publish a product',
        description: 'Makes a draft visible in the store; a draft needs at least one image. From the first publication on the variants keep their identity. Administrators and marketing only. Send the `version` of the view the action is based on: another current version is a 409 even when the product is already published. Publishing a published product changes nothing (200, same version).',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Product id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: PublicationRequest::class))),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The product after the action, or unchanged (with the same version) when it already was in the wanted status.',
                content: new OA\JsonContent(ref: new Model(type: ProductEditViewResponse::class)),
            ),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member is neither an administrator nor in marketing (problem details).'),
            new ProblemResponse(404, 'No such product, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The `type` names the cause: product-modified (the version is not the current one) or product-not-publishable (a draft without images).', 'ProductConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The `version` is missing or not a positive integer (problem details with `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(self::MANAGE_PRODUCTS)]
    public function __invoke(
        string $id,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[MapRequestPayload(
            acceptFormat: 'json',
            validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            mapWhenEmpty: true,
        )]
        PublicationRequest $publication,
    ): JsonResponse {
        // Validated by the payload mapping: a positive integer.
        \assert(\is_int($publication->version));

        try {
            $this->commandBus->dispatch(new PublishProduct($id, $publication->version, $staffMember->id()));
        } catch (\Throwable $cause) {
            throw ProductWriteFailures::translate($cause, $publication);
        }

        return $this->responder->respond($id);
    }
}
