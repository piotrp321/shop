<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

enum BenefitKind: string
{
    case Percent = 'percent';
    case Amount = 'amount';
    case FreeDelivery = 'free_delivery';
}
