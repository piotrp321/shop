<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ProductEditView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A product as the edit form needs it, with the `version` a save is based on.', required: ['id', 'code', 'version', 'status', 'firstPublishedAt', 'name', 'publicId', 'slug', 'shortDescription', 'brand', 'description', 'parameters', 'mainCategoryId', 'additionalCategoryIds', 'taxClass', 'images', 'variantAxes', 'variants', 'updatedAt', 'rating', 'price', 'purchasable'])]
final readonly class ProductEditViewResponse
{
    /**
     * @param list<ProductParameterResponse>   $parameters
     * @param list<string>                     $additionalCategoryIds
     * @param list<ProductEditImageResponse>   $images
     * @param list<string>                     $variantAxes
     * @param list<ProductEditVariantResponse> $variants
     */
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(description: 'The code of the product, its key in the files of export and import; it never changes.', example: 'NAMIOT-HALNY')]
        public string $code,
        #[OA\Property(description: 'Version of the product: send it back with a save, a publication or a withdrawal.', example: 3)]
        public int $version,
        #[OA\Property(enum: ['draft', 'published'])]
        public string $status,
        #[OA\Property(description: 'When the product was first published (RFC 3339); null while it never was.', nullable: true, example: '2026-11-01T12:30:00+00:00')]
        public ?string $firstPublishedAt,
        public string $name,
        #[OA\Property(type: 'integer', format: 'int64', minimum: 1, maximum: 9007199254740991, description: 'The public number of the product, never changed: the address of its store page is `/p<publicId>-<slug>`.', example: 123456)]
        public int $publicId,
        #[OA\Property(description: 'Worked out from the current name (never stored, not unique), for the address of the store page (a preview link).', example: 'buty-biegowe-trail')]
        public string $slug,
        public string $shortDescription,
        #[OA\Property(description: 'Brand of the product; empty when it has none.', example: 'Hallen')]
        public string $brand,
        #[OA\Property(description: 'Description of paragraphs separated by an empty line; empty when the product has none.')]
        public string $description,
        #[OA\Property(description: 'In presentation order.', type: 'array', items: new OA\Items(ref: new Model(type: ProductParameterResponse::class)))]
        public array $parameters,
        #[OA\Property(format: 'uuid')]
        public string $mainCategoryId,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string', format: 'uuid'))]
        public array $additionalCategoryIds,
        #[OA\Property(example: 'standard')]
        public string $taxClass,
        #[OA\Property(description: 'In presentation order; the first one is the main image.', type: 'array', items: new OA\Items(ref: new Model(type: ProductEditImageResponse::class)))]
        public array $images,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'), example: ['Kolor', 'Rozmiar'])]
        public array $variantAxes,
        #[OA\Property(description: 'In presentation order.', type: 'array', items: new OA\Items(ref: new Model(type: ProductEditVariantResponse::class)))]
        public array $variants,
        #[OA\Property(description: 'When the product last changed (RFC 3339).', example: '2026-11-01T12:30:00+00:00')]
        public string $updatedAt,
        #[OA\Property(ref: new Model(type: BackofficeRatingResponse::class), nullable: true, description: 'The published ratings; null without any.')]
        public ?BackofficeRatingResponse $rating,
        #[OA\Property(ref: new Model(type: BackofficePriceRangeResponse::class), nullable: true, description: 'The prices of the variants that can be bought now; null when none can (the rule of the product list).')]
        public ?BackofficePriceRangeResponse $price,
        #[OA\Property(description: 'A variant can be bought now: it has a price and a unit in stock (the rule of the product list).')]
        public bool $purchasable,
    ) {
    }

    public static function of(ProductEditView $view): self
    {
        return new self(
            $view->id,
            $view->code,
            $view->version,
            $view->status,
            $view->firstPublishedAt?->format(\DATE_ATOM),
            $view->name,
            $view->publicId,
            $view->slug,
            $view->shortDescription,
            $view->brand,
            $view->description,
            array_map(ProductParameterResponse::of(...), $view->parameters),
            $view->mainCategoryId,
            $view->additionalCategoryIds,
            $view->taxClass,
            array_map(ProductEditImageResponse::of(...), $view->images),
            $view->variantAxes,
            array_map(ProductEditVariantResponse::of(...), $view->variants),
            $view->updatedAt->format(\DATE_ATOM),
            BackofficeRatingResponse::ofNullable($view->rating),
            BackofficePriceRangeResponse::ofNullable($view->price),
            $view->purchasable,
        );
    }
}
