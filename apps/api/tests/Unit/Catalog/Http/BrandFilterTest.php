<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Http;

use App\Catalog\UI\Http\BrandFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;

final class BrandFilterTest extends TestCase
{
    public function testRepeatedKeyKeepsTheBrandsInTheOrderSentWithoutRepeats(): void
    {
        $filter = BrandFilter::fromQueryString('brand=Alpina&q=x&brand='.rawurlencode('Nord Face').'&brand=Alpina&brand=alpina');

        self::assertCount(0, $this->violations($filter));
        self::assertSame(['Alpina', 'Nord Face', 'alpina'], $filter->brands());
    }

    public function testLimitsAreInclusive(): void
    {
        $query = implode('&', array_map(static fn (int $i): string => 'brand=b'.$i, range(1, 19))).'&brand='.str_repeat('m', 60);

        self::assertCount(0, $this->violations(BrandFilter::fromQueryString($query)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidQueryStrings(): iterable
    {
        yield 'empty brand' => ['brand=', 'Marka ma od 1 do 60 znaków.'];
        yield 'brand of 61 characters' => ['brand='.str_repeat('m', 61), 'Marka ma od 1 do 60 znaków.'];
        yield 'malformed UTF-8' => ['brand=%FF', 'Marka zawiera niedozwolone znaki.'];
        yield 'bracket form' => ['brand%5B%5D=Alpina', 'Podaj marki jako powtórzony klucz brand, nie brand[].'];
        yield '21 brands' => [implode('&', array_map(static fn (int $i): string => 'brand=b'.$i, range(1, 21))), 'Można podać najwyżej 20 marek.'];
    }

    #[DataProvider('invalidQueryStrings')]
    public function testInvalidBrandIsReportedOnTheBrandPath(string $queryString, string $message): void
    {
        $violations = $this->violations(BrandFilter::fromQueryString($queryString));

        self::assertCount(1, $violations);
        self::assertSame('brand', $violations->get(0)->getPropertyPath());
        self::assertSame($message, $violations->get(0)->getMessage());
    }

    public function testCollectingStopsOnceTheLimitIsExceeded(): void
    {
        $filter = BrandFilter::fromQueryString(implode('&', array_fill(0, 5000, 'brand=x')));

        self::assertSame(['x'], $filter->brands());
        self::assertCount(1, $this->violations($filter));
    }

    private function violations(BrandFilter $filter): ConstraintViolationListInterface
    {
        return Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($filter);
    }
}
