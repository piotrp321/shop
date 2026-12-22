<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\UI\Http\Validation\ValidProductWrite;

/**
 * Body of PUT /api/v1/admin/products/{id}: the `version` the edit is based on and the whole data of the product. The values are taken as JSON gives them and validated by {@see ValidProductWrite}, never cast; a missing key is
 * a violation at its field. Unknown keys are ignored.
 */
#[ValidProductWrite]
final readonly class UpdateProductRequest
{
    public function __construct(
        public mixed $version = null,
        public mixed $name = null,
        public mixed $shortDescription = null,
        public mixed $brand = null,
        public mixed $description = null,
        public mixed $parameters = null,
        public mixed $mainCategoryId = null,
        public mixed $additionalCategoryIds = null,
        public mixed $taxClass = null,
        public mixed $images = null,
        public mixed $variantAxes = null,
        public mixed $variants = null,
    ) {
    }

    /**
     * Only after the body was validated.
     */
    public function data(): ProductWriteData
    {
        return ProductWriteData::of($this->name, $this->shortDescription, $this->brand, $this->description, $this->parameters, $this->mainCategoryId, $this->additionalCategoryIds, $this->taxClass, $this->images, $this->variantAxes, $this->variants);
    }
}
