<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\UI\Http\Validation\ValidProductWrite;

/**
 * Body of POST /api/v1/admin/products: the whole data of a new product. The values are taken as JSON gives them and validated by {@see ValidProductWrite}, never cast; a missing key is
 * a violation at its field. Unknown keys are ignored.
 */
#[ValidProductWrite]
final readonly class CreateProductRequest
{
    public function __construct(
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
        public mixed $code = null,
    ) {
    }

    // The code as written, empty when absent; only after the body was validated.
    public function code(): string
    {
        \assert(null === $this->code || \is_string($this->code));

        return $this->code ?? '';
    }

    /**
     * Only after the body was validated.
     */
    public function data(): ProductWriteData
    {
        return ProductWriteData::of($this->name, $this->shortDescription, $this->brand, $this->description, $this->parameters, $this->mainCategoryId, $this->additionalCategoryIds, $this->taxClass, $this->images, $this->variantAxes, $this->variants);
    }
}
