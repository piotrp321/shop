<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\EditProduct;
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
    /** A UUID in any letter case; anything else matches no route (404), like an unknown product. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
        private readonly ProductViewResponder $responder,
    ) {
    }

    #[Route('/api/v1/admin/products/{id}', name: 'catalog_edit_product', requirements: ['id' => self::UUID], methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_MANAGE)]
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
