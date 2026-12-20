<?php

declare(strict_types=1);

namespace App\Cart\UI\Http;

use App\Cart\Application\View\FromPromotionView;

final readonly class FromPromotionResponse
{
    public function __construct(
        public ?int $lowestPriorGross,
    ) {
    }

    public static function of(FromPromotionView $view): self
    {
        return new self($view->lowestPriorGross);
    }
}
