<?php

declare(strict_types=1);

namespace App\Cart\UI\Http;

use App\Cart\Application\View\VariantPromotionView;

final readonly class VariantOfferPromotionResponse
{
    public function __construct(
        public string $endsAt,
        public ?int $lowestPriorGross,
    ) {
    }

    public static function of(VariantPromotionView $view): self
    {
        return new self($view->endsAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM), $view->lowestPriorGross);
    }
}
