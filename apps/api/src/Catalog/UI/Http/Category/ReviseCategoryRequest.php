<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of PUT /api/v1/admin/categories/{id}: the name and the slug as they should be, and the version they are based
 * on. Strict types; every key is required.
 */
final readonly class ReviseCategoryRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: CategoryBodyRules::NAME),
            new Assert\Type('string', message: CategoryBodyRules::NAME_TYPE),
        ])]
        public mixed $name,
        #[Assert\Sequentially([
            new Assert\NotNull(message: CategoryBodyRules::SLUG),
            new Assert\Type('string', message: CategoryBodyRules::SLUG_TYPE),
        ])]
        public mixed $slug,
        #[Assert\Sequentially([
            new Assert\NotNull(message: CategoryBodyRules::VERSION),
            new Assert\Type('integer', message: CategoryBodyRules::VERSION),
            new Assert\Positive(message: CategoryBodyRules::VERSION),
        ])]
        public mixed $version,
    ) {
    }

    #[Assert\Callback]
    public function validateValues(ExecutionContextInterface $context): void
    {
        CategoryBodyRules::validateNameAndSlug($context, $this->name, $this->slug);
    }
}
