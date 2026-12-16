<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * What a product section of the home page shows: the newest products, the products on promotion or the products of one
 * category.
 */
enum HomeSectionKind: string
{
    case New = 'new';
    case Promotions = 'promotions';
    case Category = 'category';
}
