<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/categories. Strict types; every key is required (`parentId` null for a root).
 */
final readonly class CreateCategoryRequest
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
        public mixed $parentId,
    ) {
    }

    #[Assert\Callback]
    public function validateValues(ExecutionContextInterface $context): void
    {
        CategoryBodyRules::validateNameAndSlug($context, $this->name, $this->slug);
        CategoryBodyRules::validateParent($context, $this->parentId);
    }
}
