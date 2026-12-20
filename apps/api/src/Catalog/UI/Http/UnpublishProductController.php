<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\UnpublishProduct;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class UnpublishProductController
{
    /** A UUID in any letter case; anything else matches no route (404), like an unknown product. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
        private readonly ProductViewResponder $responder,
    ) {
    }

    #[Route('/api/v1/admin/products/{id}/unpublish', name: 'catalog_unpublish_product', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_MANAGE)]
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
            $this->commandBus->dispatch(new UnpublishProduct($id, $publication->version, $staffMember->id()));
        } catch (\Throwable $cause) {
            throw ProductWriteFailures::translate($cause, $publication);
        }

        return $this->responder->respond($id);
    }
}
