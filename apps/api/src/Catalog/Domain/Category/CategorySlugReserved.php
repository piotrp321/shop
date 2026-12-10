<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Category;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * A root category would have the address of a product or of a page of the store (CategorySlug::isReservedAtRoot()).
 */
final class CategorySlugReserved extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/category-slug-reserved';

    public function __construct()
    {
        parent::__construct('Ten slug jest zajęty przez adres sklepu (strona produktu albo strona systemowa); kategoria główna musi mieć inny.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
