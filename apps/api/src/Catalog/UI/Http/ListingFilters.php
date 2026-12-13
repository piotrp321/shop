<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Shared\UI\Http\BrandFilter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The repeated keys of a store listing (`option`, `parameter`, `brand`), read from the raw query string of
 * GET /api/v1/products and GET /api/v1/product-facets and validated: an invalid one is a 400 with its violations.
 */
final readonly class ListingFilters
{
    /**
     * @param array<int|string, list<string>> $options    wanted values per axis
     * @param array<int|string, list<string>> $parameters wanted values per filterable parameter name
     * @param list<string>                    $brands
     */
    private function __construct(public array $options, public array $parameters, public array $brands)
    {
    }

    /**
     * @throws ValidationFailedException
     */
    public static function of(Request $request, ValidatorInterface $validator): self
    {
        $queryString = $request->server->getString('QUERY_STRING');
        $options = PairFilter::options($queryString);
        $parameters = PairFilter::parameters($queryString);
        $brands = BrandFilter::fromQueryString($queryString);
        foreach ([$options, $parameters, $brands] as $filter) {
            $violations = $validator->validate($filter);
            if (\count($violations) > 0) {
                throw new ValidationFailedException($filter, $violations);
            }
        }

        return new self($options->pairs(), $parameters->pairs(), $brands->brands());
    }
}
