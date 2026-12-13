<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\RepeatedQueryKey;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The repeated `brand` key of GET /api/v1/products: the wanted brands, any of them. A brand with a control character or
 * with nothing but white space is refused, as no product has one. The violation messages never contain the submitted value.
 */
final readonly class BrandFilter
{
    public const string KEY = 'brand';
    public const int MAX_BRANDS = 20;
    public const int MAX_LENGTH = 60;

    private function __construct(private RepeatedQueryKey $brands)
    {
    }

    public static function fromQueryString(string $queryString): self
    {
        return new self(RepeatedQueryKey::read($queryString, self::KEY, self::MAX_BRANDS));
    }

    /**
     * The brands of an export filter: one per line (a brand has no line break, so the lines cannot be ambiguous).
     */
    public static function fromLines(?string $lines): self
    {
        return new self(RepeatedQueryKey::of(null === $lines ? [] : explode("\n", $lines)));
    }

    /**
     * The brands in the order sent, without repeats. Only meaningful for a valid filter.
     *
     * @return list<string>
     */
    public function brands(): array
    {
        return array_values(array_unique($this->brands->values));
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if ($this->brands->bracketForm) {
            $context->buildViolation('Podaj marki jako powtórzony klucz brand, nie brand[].')->atPath(self::KEY)->addViolation();
        }
        if (\count($this->brands->values) > self::MAX_BRANDS) {
            $context->buildViolation('Można podać najwyżej 20 marek.')->atPath(self::KEY)->addViolation();

            return;
        }
        foreach ($this->brands->values as $brand) {
            if (!mb_check_encoding($brand, 'UTF-8') || Text::hasForbiddenCharacters($brand)) {
                $context->buildViolation('Marka zawiera niedozwolone znaki.')->atPath(self::KEY)->addViolation();

                return;
            }
            if (Text::length($brand) < 1 || mb_strlen($brand) > self::MAX_LENGTH) {
                $context->buildViolation('Marka ma od 1 do 60 znaków.')->atPath(self::KEY)->addViolation();

                return;
            }
        }
    }
}
