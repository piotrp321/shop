<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http;

use App\Pricing\Domain\Price\GrossPrice;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/variants/{variantId}/price. Both keys are required. The values are taken as JSON gives
 * them and validated, never cast: a number in a string or with a fraction (also `100.0`) is a violation, not an
 * integer. Typed `int` properties would let PHP cast such a value on the way in. The actor is never part of the body,
 * it comes from the token.
 */
final readonly class ChangePriceRequest
{
    public function __construct(
        // In order up to the first violation, so the field gives one, in Polish and in złoty as GrossPrice::MIN and MAX read
        // in złoty (a functional test keeps them in step). The default range message would give the range in grosze.
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Cena brutto jest wymagana.'),
            new Assert\Type('integer', message: 'Cena brutto musi być liczbą całkowitą w groszach.'),
            new Assert\Range(notInRangeMessage: 'Cena brutto musi wynosić od 0,01 zł do 999 999,99 zł.', min: GrossPrice::MIN, max: GrossPrice::MAX),
        ])]
        public mixed $gross,
        #[Assert\Type('integer', message: 'Wersja ceny musi być liczbą całkowitą albo null.')]
        public mixed $version,
    ) {
    }
}
