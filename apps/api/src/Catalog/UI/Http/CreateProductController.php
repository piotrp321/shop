<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\CreateProduct;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Domain\Product\UnknownVariant;
use App\Shared\Infrastructure\Http\Idempotency\AdminCreations;
use App\Shared\UI\Http\IdempotencyKeyHeader;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

final class CreateProductController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
        private readonly ProductViewResponder $responder,
        private readonly AdminCreations $creations,
    ) {
    }

    #[Route('/api/v1/admin/products', name: 'catalog_create_product', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'createProduct',
        summary: 'Create a product',
        description: 'Creates a product as a draft (it is not in the store until it is published). Requires the `catalog.products.manage` permission. The API gives the product and its new variants their ids, and PostgreSQL its public number. '
            .'A `variantId` in this body names no variant of the new product, so it is a 422. The product records the staff member of the token and the time of the change.'.IdempotencyKeyHeader::REPLAY,
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: IdempotencyKeyHeader::NAME, in: 'header', required: true, description: IdempotencyKeyHeader::DESCRIPTION, schema: new OA\Schema(type: 'string', maxLength: 100, minLength: 1, pattern: IdempotencyKeyHeader::PATTERN)),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CreateProductRequest::class))),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The created product.',
                content: new OA\JsonContent(ref: new Model(type: ProductEditViewResponse::class)),
            ),
            new OA\Response(response: 200, description: 'The product created earlier by a request with the same key and body.', content: new OA\JsonContent(ref: new Model(type: ProductEditViewResponse::class))),
            new ProblemResponse(400, 'The body is not valid JSON, or the `Idempotency-Key` header is missing or malformed (problem details, the header with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.products.manage` permission (problem details).'),
            new ProblemResponse(409, 'The code belongs to another product (`type` product-code-taken), an SKU was taken by a variant of another product between the check and the write (`type` sku-taken; the same refusal found before the write is a 422 at the SKU), or the search index is being rebuilt, which pauses the creation of products until it ends (`type` search-rebuild-running), or the key was used for another body (`type` creation-key-reused).', 'ProductConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a category or a variant does not exist, an original of an image is not stored (problem details with `violations`, each at the path of its field).'),
            new ProblemResponse(503, 'The image storage (Garage) is unavailable, or the keys of the token issuer cannot be fetched (problem details without detail). Nothing was saved; the request can be repeated.'),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_MANAGE)]
    public function __invoke(
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        Request $request,
        #[MapRequestPayload(
            acceptFormat: 'json',
            validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            mapWhenEmpty: true,
        )]
        CreateProductRequest $product,
    ): JsonResponse {
        $data = $product->data();

        foreach ($data->variants as $index => $row) {
            // A new product has no variants to keep.
            if (null !== $row['variantId']) {
                throw ProductWriteFailures::unprocessable($product, \sprintf('variants[%d].variantId', $index), new UnknownVariant($index)->getMessage());
            }
        }
        $key = IdempotencyKeyHeader::of($request);

        try {
            $creation = $this->creations->create($staffMember->id(), $key, 'createProduct', $product, fn (string $id) => $this->commandBus->dispatch(new CreateProduct(
                $id,
                $data->name,
                $data->shortDescription,
                $data->brand,
                $data->description,
                $data->parameters,
                $data->mainCategoryId,
                $data->additionalCategoryIds,
                $data->taxClass,
                $data->images,
                $data->variantAxes,
                array_map(static fn (array $row): array => ['id' => Uuid::v7()->toRfc4122(), 'values' => $row['values'], 'sku' => $row['sku'], 'ean' => $row['ean']], $data->variants),
                ProductStatus::Draft,
                $staffMember->id(),
                $product->code(),
            )));
        } catch (\Throwable $cause) {
            throw ProductWriteFailures::translate($cause, $product);
        }

        return $this->responder->respond($creation->id, $creation->created ? Response::HTTP_CREATED : Response::HTTP_OK);
    }
}
