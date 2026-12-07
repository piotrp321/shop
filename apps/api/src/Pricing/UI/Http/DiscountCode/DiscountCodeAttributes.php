<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\DiscountCode;

/**
 * The attribute of DiscountCodeVoter (Infrastructure): the controllers only know its name.
 */
final class DiscountCodeAttributes
{
    public const string MANAGE_DISCOUNT_CODES = 'MANAGE_DISCOUNT_CODES';
    public const string EXPORT_DISCOUNT_CODES = 'EXPORT_DISCOUNT_CODES';
}
