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
