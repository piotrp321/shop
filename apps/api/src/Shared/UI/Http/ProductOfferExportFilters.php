<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use App\Shared\Infrastructure\Csv\CsvFormat;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The offer filters of the panel's product list in the filters of an export started from it (docs/features/csv-transfer/
 * spec.md, E1): availability, price range in grosze and brands, with the list's rules ({@see ProductOfferFilterRules}).
 * The filter values are texts, so the brands of the list's repeated `brand` key come as one text, a brand per line.
 * The class declares the public properties `?string $availability`, `$priceMin`, `$priceMax` and `$brand`.
 */
trait ProductOfferExportFilters
{
    public function purchasable(): ?bool
    {
        return null === $this->availability ? null : ProductOfferFilterRules::AVAILABLE === $this->availability;
    }

    public function priceMinGrosze(): ?int
    {
        return null === $this->priceMin ? null : (int) $this->priceMin;
    }

    public function priceMaxGrosze(): ?int
    {
        return null === $this->priceMax ? null : (int) $this->priceMax;
    }

    /**
     * The brands in the order sent, without repeats.
     *
     * @return list<string>
     */
    public function brands(): array
    {
        return BrandFilter::fromLines($this->brand)->brands();
    }

    /**
     * The labels of the offer filters in the description of the export.
     *
     * @return list<string>
     */
    public function offerLabels(): array
    {
        $labels = [];
        if (null !== $this->availability) {
            $labels[] = 'Dostępność: '.(ProductOfferFilterRules::AVAILABLE === $this->availability ? 'Dostępne' : 'Niedostępne');
        }
        $amount = static fn (string $grosze): string => CsvFormat::amount((int) $grosze).' zł';
        if (null !== $this->priceMin && null !== $this->priceMax) {
            $labels[] = 'Cena: '.$amount($this->priceMin).' – '.$amount($this->priceMax);
        } elseif (null !== $this->priceMin) {
            $labels[] = 'Cena: od '.$amount($this->priceMin);
        } elseif (null !== $this->priceMax) {
            $labels[] = 'Cena: do '.$amount($this->priceMax);
        }
        if ([] !== $this->brands()) {
            $labels[] = 'Marka: '.implode(', ', $this->brands());
        }

        return $labels;
    }

    #[Assert\Callback]
    public function validateOfferFilters(ExecutionContextInterface $context): void
    {
        // A contextual validator keeps the path of atPath(), so each field gets its own.
        $validator = static fn () => $context->getValidator()->inContext($context);
        $validator()->atPath('availability')->validate($this->availability, new Assert\Choice(choices: [ProductOfferFilterRules::AVAILABLE, ProductOfferFilterRules::UNAVAILABLE], message: ProductOfferFilterRules::BAD_AVAILABILITY));
        foreach (['priceMin' => $this->priceMin, 'priceMax' => $this->priceMax] as $path => $price) {
            $validator()->atPath($path)->validate($price, [new Assert\NotBlank(allowNull: true), new Assert\Regex(pattern: ProductOfferFilterRules::GROSZE_PATTERN, message: ProductOfferFilterRules::BAD_PRICE)]);
        }
        ProductOfferFilterRules::validatePriceRange($context, $this->priceMin, $this->priceMax);
        $validator()->validate(BrandFilter::fromLines($this->brand));
    }
}
