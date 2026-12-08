<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

/**
 * The attribute of PromotionVoter (Infrastructure): the controllers only know its name.
 */
final class PromotionAttributes
{
    public const string MANAGE_PROMOTIONS = 'MANAGE_PROMOTIONS';
    public const string EXPORT_PROMOTIONS = 'EXPORT_PROMOTIONS';
}
