<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/categories/{id}/move: the parent and the place among its children, and the version the
 * move is based on. The same parent is a new order. Strict types; every key is required.
 */
final readonly class MoveCategoryRequest
{
    public function __construct(
        public mixed $parentId,
        #[Assert\Sequentially([
            new Assert\NotNull(message: CategoryBodyRules::POSITION),
            new Assert\Type('integer', message: CategoryBodyRules::POSITION),
            new Assert\PositiveOrZero(message: CategoryBodyRules::POSITION),
        ])]
        public mixed $position,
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
        CategoryBodyRules::validateParent($context, $this->parentId);
    }
}
