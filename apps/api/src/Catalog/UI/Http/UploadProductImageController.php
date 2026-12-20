<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\StoredProductImage;
use App\Catalog\Application\Command\StoreProductImage;
use App\Catalog\Application\Image\InvalidImageUpload;
use App\Catalog\Application\Port\ProductImageStorageUnavailable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class UploadProductImageController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'command.bus')] MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/product-images', name: 'catalog_upload_product_image', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_MANAGE)]
    public function __invoke(Request $request): JsonResponse
    {
        // PHP drops the whole body of a request above post_max_size, so the file would be missing: the header tells why.
        $limit = ini_parse_quantity((string) \ini_get('post_max_size'));
        $length = $request->headers->get('Content-Length');
        if ($limit > 0 && null !== $length && ctype_digit($length) && (int) $length > $limit) {
            throw InvalidImageUpload::tooLarge();
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            throw InvalidImageUpload::missingFile();
        }
        if (!$file->isValid()) {
            throw \UPLOAD_ERR_INI_SIZE === $file->getError() || \UPLOAD_ERR_FORM_SIZE === $file->getError() ? InvalidImageUpload::tooLarge() : InvalidImageUpload::notReceived();
        }
        $contents = file_get_contents($file->getPathname());
        if (false === $contents) {
            throw InvalidImageUpload::notReceived();
        }

        try {
            /** @var StoredProductImage $image */
            $image = $this->handle(new StoreProductImage($contents));
        } catch (ProductImageStorageUnavailable $cause) {
            // An outage of the image storage is a 503.
            throw new ServiceUnavailableHttpException(previous: $cause);
        }

        return new JsonResponse(ImageUploadResponse::of($image), Response::HTTP_CREATED);
    }
}
