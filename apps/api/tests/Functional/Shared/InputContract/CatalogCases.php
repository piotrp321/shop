<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Catalog\Application\Query\BackofficeProduct;
use App\Catalog\Application\Query\ProductCursor;
use App\Catalog\Application\Query\ProductSort;
use Symfony\Component\Uid\Uuid;

/**
 * Rows of the input contract of the operations of Catalog.
 */
final class CatalogCases
{
    private const string PRODUCTS = 'GET /api/v1/products';
    private const string FACETS = 'GET /api/v1/product-facets';
    private const string SUGGESTIONS = 'GET /api/v1/search-suggestions';
    private const string BACKOFFICE_PRODUCTS = 'GET /api/v1/admin/products';
    private const string PRODUCT_TILES = 'GET /api/v1/product-tiles';
    private const string SEARCH_STATUS = 'GET /api/v1/admin/products/{id}/search-status';
    private const string BAD_PRICE = 'Cena musi być liczbą całkowitą groszy, 0 albo więcej.';
    private const string BAD_PARAMETER_LENGTH = 'Nazwa parametru ma od 1 do 60 znaków, a wartość od 1 do 200.';
    private const string BAD_BRAND_LENGTH = 'Marka ma od 1 do 60 znaków.';
    private const string BAD_OPTION_LENGTH = 'Oś opcji ma od 1 do 30 znaków, a wartość od 1 do 40.';

    /**
     * @return iterable<InputCase>
     */
    public static function all(): iterable
    {
        yield from self::products();
        yield from self::facets();
        yield from self::suggestions();
        yield from self::backofficeProducts();

        $tiles = [
            'no productId' => ['', [['productId', ValidatorRows::AT_LEAST_ONE]]],
            'empty element' => ['productId=', [['productId[0]', ValidatorRows::BLANK]]],
            'productId=abc' => ['productId=abc', [['productId[0]', ValidatorRows::UUID]]],
        ];
        foreach ($tiles as $label => [$invalid, $violations]) {
            yield InputCase::query(self::PRODUCT_TILES, null, 'product', 'productId', $label, 'productId={productId}', $invalid, $violations);
        }

        yield ValidatorRows::ofAnotherKind('GET /api/v1/categories/redirect', null, 'categoryRedirect', 'path', 'path={path}', 'Adres kategorii to od 1 do 4 slugów rozdzielonych ukośnikiem.');
        yield ValidatorRows::ofAnotherKind('GET /api/v1/admin/categories', InputCase::STAFF, InputContractFixtures::NONE, 'withCounts', 'withCounts=true', 'Parametr withCounts przyjmuje tylko wartość true.');
        yield ValidatorRows::ofAnotherKind('DELETE /api/v1/admin/categories/{id}', InputCase::STAFF, 'category', 'version', 'version=1', 'Wersja musi być dodatnią liczbą całkowitą.');
    }

    /**
     * A cursor of the lists of products of the panel (also behind the lists of stocks and prices) in the default sort.
     */
    public static function productCursor(): string
    {
        return ProductCursor::after(new BackofficeProduct(Uuid::v4()->toRfc4122(), 'KOD', 'Namiot', new \DateTimeImmutable()), ProductSort::Name)->encode();
    }

    /**
     * @return iterable<InputCase>
     */
    private static function products(): iterable
    {
        yield from self::filters(self::PRODUCTS);
        yield from ValidatorRows::perPage(self::PRODUCTS, null, InputContractFixtures::NONE, 48);
        foreach (['count[]=x' => ValidatorRows::TYPE, 'count=true' => ValidatorRows::CHOICE] as $invalid => $title) {
            yield InputCase::query(self::PRODUCTS, null, InputContractFixtures::NONE, 'count', $invalid, 'count=false', $invalid, [['count', $title]]);
        }
        foreach (['sort[]=x' => ValidatorRows::TYPE, 'sort=cheapest' => ValidatorRows::CHOICE] as $invalid => $title) {
            yield InputCase::query(self::PRODUCTS, null, InputContractFixtures::NONE, 'sort', $invalid, 'sort=price_asc', $invalid, [['sort', $title]]);
        }
        yield InputCase::query(self::PRODUCTS, null, InputContractFixtures::NONE, 'sort', 'relevance without q', 'sort=relevance&q=namiot', 'sort=relevance', [['sort', 'To sortowanie wymaga szukanej frazy.']]);
        $pages = [
            'page=abc' => ValidatorRows::TYPE,
            'page=1.5' => ValidatorRows::TYPE,
            'page=' => ValidatorRows::TYPE,
            'page[]=x' => ValidatorRows::TYPE,
            'page=0' => ValidatorRows::POSITIVE,
            'page=-1' => ValidatorRows::POSITIVE,
        ];
        foreach ($pages as $invalid => $title) {
            yield InputCase::query(self::PRODUCTS, null, InputContractFixtures::NONE, 'page', $invalid, 'page=2', $invalid, [['page', $title]]);
        }
    }

    /**
     * The facets of the list: every filter of the list, none of the page and the sort.
     *
     * @return iterable<InputCase>
     */
    private static function facets(): iterable
    {
        yield from self::filters(self::FACETS);
    }

    /**
     * The phrase of the suggestions is required: a request without one is a violation, not an empty answer.
     *
     * @return iterable<InputCase>
     */
    private static function suggestions(): iterable
    {
        yield from ValidatorRows::phrase(self::SUGGESTIONS, null);
        yield InputCase::query(self::SUGGESTIONS, null, InputContractFixtures::NONE, 'q', 'q missing', 'q=namiot', 'x=1', [['q', 'Podaj szukaną frazę.']]);
        yield InputCase::query(self::SUGGESTIONS, null, InputContractFixtures::NONE, 'q', 'q empty', 'q=namiot', 'q=', [['q', ValidatorRows::tooShort(2)]]);
    }

    /**
     * The filters of the list of products and of its facets.
     *
     * @return iterable<InputCase>
     */
    private static function filters(string $operation): iterable
    {
        yield from ValidatorRows::category($operation, null);
        yield from ValidatorRows::phrase($operation, null);

        yield from self::prices($operation, null);
        foreach (['available[]=x' => ValidatorRows::TYPE, 'available=false' => ValidatorRows::CHOICE] as $invalid => $title) {
            yield InputCase::query($operation, null, InputContractFixtures::NONE, 'available', $invalid, 'available=true', $invalid, [['available', $title]]);
        }
        yield from self::options($operation);
        yield from self::parameters($operation);
        yield from self::brands($operation);
    }

    /**
     * The repeated `option` key of the list of products: each invalid value has a valid one at the same limit.
     *
     * @return iterable<InputCase>
     */
    private static function options(string $operation): iterable
    {
        $cases = [
            'option[]=x' => ['option=Kolor%3Aczarne', 'option%5B%5D=Kolor%3Aczarne', 'Podaj opcje jako powtórzony klucz option, nie option[].'],
            'without a colon' => ['option=Kolor%3Aczarne', 'option=Kolor', 'Opcja musi mieć postać oś:wartość.'],
            'invalid UTF-8' => ['option=Kolor%3Aczarne', 'option=Kolor%3A%FF', 'Opcja zawiera niedozwolone znaki.'],
            'control character' => ['option=Kolor%3Aczarne', 'option=Kolor%3Acza%00rne', 'Opcja zawiera niedozwolone znaki.'],
            'value of white space only' => ['option=Kolor%3Ax', 'option=Kolor%3A%C2%A0', self::BAD_OPTION_LENGTH],
            'axis over 30 characters' => ['option='.str_repeat('a', 30).'%3Ax', 'option='.str_repeat('a', 31).'%3Ax', self::BAD_OPTION_LENGTH],
            'value over 40 characters' => ['option=Kolor%3A'.str_repeat('a', 40), 'option=Kolor%3A'.str_repeat('a', 41), self::BAD_OPTION_LENGTH],
            '51 options' => [
                self::optionEntries(50, static fn (int $i): string => 'Kolor%3A'.$i),
                self::optionEntries(51, static fn (int $i): string => 'Kolor%3A'.$i),
                'Można podać najwyżej 50 opcji.',
            ],
            'options of 6 axes' => [
                self::optionEntries(5, static fn (int $i): string => 'Os'.$i.'%3Ax'),
                self::optionEntries(6, static fn (int $i): string => 'Os'.$i.'%3Ax'),
                'Można podać opcje najwyżej 5 różnych osi.',
            ],
        ];
        foreach ($cases as $label => [$valid, $invalid, $title]) {
            yield InputCase::query($operation, null, InputContractFixtures::NONE, 'option', $label, $valid, $invalid, [['option', $title]]);
        }
    }

    /**
     * The repeated `parameter` key: each invalid value has a valid one at the same limit.
     *
     * @return iterable<InputCase>
     */
    private static function parameters(string $operation): iterable
    {
        $cases = [
            'parameter[]=x' => ['parameter=Kraj%3APolska', 'parameter%5B%5D=Kraj%3APolska', 'Podaj parametry jako powtórzony klucz parameter, nie parameter[].'],
            'without a colon' => ['parameter=Kraj%3APolska', 'parameter=Kraj', 'Parametr musi mieć postać nazwa:wartość.'],
            'invalid UTF-8' => ['parameter=Kraj%3APolska', 'parameter=Kraj%3A%FF', 'Parametr zawiera niedozwolone znaki.'],
            'line separator' => ['parameter=Kraj%3APolska', 'parameter=Kraj%3APol%E2%80%A8ska', 'Parametr zawiera niedozwolone znaki.'],
            'name of white space only' => ['parameter=x%3APolska', 'parameter=%C2%A0%3APolska', self::BAD_PARAMETER_LENGTH],
            'name over 60 characters' => ['parameter='.str_repeat('a', 60).'%3Ax', 'parameter='.str_repeat('a', 61).'%3Ax', self::BAD_PARAMETER_LENGTH],
            'value over 200 characters' => ['parameter=Kraj%3A'.str_repeat('a', 200), 'parameter=Kraj%3A'.str_repeat('a', 201), self::BAD_PARAMETER_LENGTH],
            'empty value' => ['parameter=Kraj%3Ax', 'parameter=Kraj%3A', self::BAD_PARAMETER_LENGTH],
            '51 parameters' => [
                self::repeated('parameter', 50, static fn (int $i): string => 'Kraj%3A'.$i),
                self::repeated('parameter', 51, static fn (int $i): string => 'Kraj%3A'.$i),
                'Można podać najwyżej 50 parametrów.',
            ],
            'parameters of 6 names' => [
                self::repeated('parameter', 5, static fn (int $i): string => 'Nazwa'.$i.'%3Ax'),
                self::repeated('parameter', 6, static fn (int $i): string => 'Nazwa'.$i.'%3Ax'),
                'Można podać parametry najwyżej 5 różnych nazw.',
            ],
        ];
        foreach ($cases as $label => [$valid, $invalid, $title]) {
            yield InputCase::query($operation, null, InputContractFixtures::NONE, 'parameter', $label, $valid, $invalid, [['parameter', $title]]);
        }
    }

    /**
     * The price range of the list in grosze, shared by the store and the panel.
     *
     * @param 'customer'|'staff'|null $staff
     *
     * @return iterable<InputCase>
     */
    private static function prices(string $operation, ?string $staff): iterable
    {
        foreach (['priceMin', 'priceMax'] as $price) {
            foreach ([$price.'[]=x' => ValidatorRows::TYPE, $price.'=' => ValidatorRows::BLANK] as $invalid => $title) {
                yield InputCase::query($operation, $staff, InputContractFixtures::NONE, $price, $invalid, $price.'=1000', $invalid, [[$price, $title]]);
            }
        }
        foreach (['abc', '-1', '1.5'] as $value) {
            foreach (['priceMin', 'priceMax'] as $price) {
                yield InputCase::query($operation, $staff, InputContractFixtures::NONE, $price, $price.'='.$value, $price.'=0', $price.'='.$value, [[$price, self::BAD_PRICE]]);
            }
        }
        yield InputCase::query($operation, $staff, InputContractFixtures::NONE, 'priceMin', 'priceMin above priceMax', 'priceMin=5&priceMax=5', 'priceMin=6&priceMax=5', [['priceMin', 'Cena minimalna nie może być wyższa niż maksymalna.']]);
    }

    /**
     * The repeated `brand` key: each invalid value has a valid one at the same limit.
     *
     * @param 'customer'|'staff'|null $staff
     *
     * @return iterable<InputCase>
     */
    private static function brands(string $operation, ?string $staff = null): iterable
    {
        $cases = [
            'brand[]=x' => ['brand=Nike', 'brand%5B%5D=Nike', 'Podaj marki jako powtórzony klucz brand, nie brand[].'],
            'invalid UTF-8' => ['brand=Nike', 'brand=Nik%FF', 'Marka zawiera niedozwolone znaki.'],
            'control character' => ['brand=Nike', 'brand=Ni%00ke', 'Marka zawiera niedozwolone znaki.'],
            'white space only' => ['brand=Nike', 'brand=%C2%A0', self::BAD_BRAND_LENGTH],
            'empty' => ['brand=Nike', 'brand=', self::BAD_BRAND_LENGTH],
            'over 60 characters' => ['brand='.str_repeat('a', 60), 'brand='.str_repeat('a', 61), self::BAD_BRAND_LENGTH],
            '21 brands' => [
                self::repeated('brand', 20, static fn (int $i): string => 'Marka'.$i),
                self::repeated('brand', 21, static fn (int $i): string => 'Marka'.$i),
                'Można podać najwyżej 20 marek.',
            ],
        ];
        foreach ($cases as $label => [$valid, $invalid, $title]) {
            yield InputCase::query($operation, $staff, InputContractFixtures::NONE, 'brand', $label, $valid, $invalid, [['brand', $title]]);
        }
    }

    /**
     * `$count` repeated `$key` keys, the value of the i-th (from 1) given by `$entry`.
     *
     * @param \Closure(int): string $entry
     */
    private static function repeated(string $key, int $count, \Closure $entry): string
    {
        return implode('&', array_map(static fn (int $i): string => $key.'='.$entry($i), range(1, $count)));
    }

    /**
     * `$count` repeated `option` keys, the value of the i-th (from 1) given by `$entry`.
     *
     * @param \Closure(int): string $entry
     */
    private static function optionEntries(int $count, \Closure $entry): string
    {
        return implode('&', array_map(static fn (int $i): string => 'option='.$entry($i), range(1, $count)));
    }

    /**
     * @return iterable<InputCase>
     */
    private static function backofficeProducts(): iterable
    {
        $staff = InputCase::STAFF;
        yield from ValidatorRows::category(self::BACKOFFICE_PRODUCTS, $staff);
        yield from ValidatorRows::phrase(self::BACKOFFICE_PRODUCTS, $staff);
        yield from ValidatorRows::perPage(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, 100);
        yield from ValidatorRows::after(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, self::productCursor());
        yield from IdempotencyKeyRows::of('POST /api/v1/admin/products', $staff, 'productWrite',
            '{"name":"Buty biegowe","shortDescription":"","brand":"","description":"","parameters":[],"mainCategoryId":"{categoryId}","additionalCategoryIds":[],"taxClass":"standard","images":[],"variantAxes":[],"variants":[{"variantId":null,"values":[],"sku":"","ean":""}]}');
        yield InputCase::query(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, 'status', 'status[]=x', 'status=draft', 'status[]=x', [['status', ValidatorRows::TYPE]]);
        yield InputCase::query(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, 'status', 'unknown status', 'status=published', 'status=archived', [['status', 'Status produktu musi być jednym z: draft, published.']]);
        yield InputCase::query(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, 'after', 'after=abc', 'after='.self::productCursor(), 'after=abc', [['after', 'Kursor stronicowania jest nieprawidłowy.']]);
        yield InputCase::query(self::BACKOFFICE_PRODUCTS, $staff, 'product', 'q', 'q=ab%00', 'q=namiot', 'q=ab%00', [['q', 'Szukana fraza zawiera niedozwolone znaki.']]);

        // The version a write answered with (spec admin-queries, D12): a positive integer, whatever else the query string carries.
        foreach (['version=abc', 'version[]=1', 'version=0', 'version=-3', 'version=1.5', 'version=', 'version=1e3', 'version=99999999999999999999'] as $invalid) {
            yield InputCase::query(self::SEARCH_STATUS, $staff, 'productById', 'version', $invalid, 'version=1', $invalid, [['version', 'Wersja produktu musi być dodatnią liczbą całkowitą.']]);
        }

        yield ValidatorRows::ofAnotherKind(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, 'sort', 'sort=-price', 'Sortowanie może mieć tylko wartość name, -name, -updatedAt, updatedAt, price albo -price.');
        yield ValidatorRows::ofAnotherKind(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, 'availability', 'availability=unavailable', ValidatorRows::TYPE);
        yield ValidatorRows::ofAnotherKind(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, 'imageSize', 'imageSize=listing', ValidatorRows::TYPE);
        yield InputCase::query(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, 'imageSize', 'unknown image size', 'imageSize=listing', 'imageSize=large', [['imageSize', 'Rozmiar zdjęcia może mieć tylko wartość listing.']]);
        yield InputCase::query(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, 'availability', 'unknown availability', 'availability=available', 'availability=yes', [['availability', 'Filtr dostępności może mieć tylko wartość available albo unavailable.']]);
        yield from self::prices(self::BACKOFFICE_PRODUCTS, $staff);
        yield from self::brands(self::BACKOFFICE_PRODUCTS, $staff);
        yield ValidatorRows::ofAnotherKind(self::BACKOFFICE_PRODUCTS, $staff, InputContractFixtures::NONE, 'images', 'images=none', 'Filtr zdjęć może mieć tylko wartość none.');
    }
}
