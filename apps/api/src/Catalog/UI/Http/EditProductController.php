<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Catalog\Application\Command\EditProduct;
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

final class EditProductController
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

    #[Route('/api/v1/admin/products/{id}', name: 'catalog_edit_product', requirements: ['id' => self::UUID], methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'editProduct',
        summary: 'Edit a product',
        description: 'Replaces the whole data of the product (a form save). Administrators and marketing only. Send the `version` of the view the edit is based on: another current version is a 409 and nothing is overwritten. '
            .'A successful save raises the version even when the data did not change. A row of `variants` with the `variantId` of the product keeps that variant, a row with `null` is a new one; a variant missing from the rows is removed. '
            .'An empty `slug` derives it from the name, or keeps the slug once the product was published. The product records the staff member of the token and the time of the change.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Product id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: UpdateProductRequest::class))),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The product as saved, with its new version.',
                content: new OA\JsonContent(ref: new Model(type: ProductEditViewResponse::class)),
            ),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member is neither an administrator nor in marketing (problem details).'),
            new ProblemResponse(404, 'No such product, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The `type` names the cause: product-modified (the version is not the current one), slug-taken, sku-taken (an SKU was taken by a variant of another product between the check and the write; found before the write it is a 422 at the SKU), slug-locked (the slug of a product that was published cannot change), product-not-publishable (the last image of a published product that had images cannot be removed), variant-locked (after the first publication an axis or the meaning of a variant cannot change), variant-in-use (a removed variant has stock or reservations).', 'ProductConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a category or a variant does not exist, an original of an image is not stored, or no slug can be derived from the name (problem details with `violations`, each at the path of its field).'),
            new ProblemResponse(503, 'The image storage (Garage) is unavailable, or the keys of the token issuer cannot be fetched (problem details without detail). Nothing was saved; the request can be repeated.'),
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
        UpdateProductRequest $product,
    ): JsonResponse {
        // Validated by the payload mapping (ValidProductWrite): a positive integer.
        \assert(\is_int($product->version));
        $data = $product->data();

        try {
            $this->commandBus->dispatch(new EditProduct(
                $id,
                $product->version,
                $staffMember->id(),
                $data->name,
                $data->slug,
                $data->shortDescription,
                $data->brand,
                $data->description,
                $data->parameters,
                $data->mainCategoryId,
                $data->additionalCategoryIds,
                $data->taxClass,
                $data->images,
                $data->variantAxes,
                $data->variants,
            ));
        } catch (\Throwable $cause) {
            throw ProductWriteFailures::translate($cause, $product);
        }

        return $this->responder->respond($id);
    }
}
