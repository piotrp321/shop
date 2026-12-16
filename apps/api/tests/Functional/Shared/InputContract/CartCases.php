<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

/**
 * Rows of the input contract of the operations of Cart.
 */
final class CartCases
{
    private const string PRODUCT_OFFERS = 'GET /api/v1/product-offers';
    private const string PICKUP_POINTS = 'GET /api/v1/pickup-points';

    /**
     * @return iterable<InputCase>
     */
    public static function all(): iterable
    {
        $offers = [
            'no productId' => ['', [['productId', ValidatorRows::AT_LEAST_ONE]]],
            'empty element' => ['productId=', [['productId[0]', ValidatorRows::BLANK]]],
            'productId=abc' => ['productId=abc', [['productId[0]', ValidatorRows::UUID]]],
        ];
        foreach ($offers as $label => [$invalid, $violations]) {
            yield InputCase::query(self::PRODUCT_OFFERS, null, 'product', 'productId', $label, 'productId={productId}', $invalid, $violations);
        }

        $points = [
            'no query' => ['', 'Wpisz miejscowość albo kod pocztowy.'],
            'query[]=x' => ['query[]=x', ValidatorRows::TYPE],
            'query=%00a' => ['query=%00a', 'Wyszukiwana fraza zawiera niedozwolone znaki.'],
            'one character' => ['query=K', 'Wpisz co najmniej 2 znaki.'],
            '61 characters' => ['query='.str_repeat('a', 61), 'Wyszukiwana fraza może mieć najwyżej 60 znaków.'],
        ];
        foreach ($points as $label => [$invalid, $title]) {
            yield InputCase::query(self::PICKUP_POINTS, null, InputContractFixtures::NONE, 'query', $label, 'query=Kra', $invalid, [['query', $title]]);
            yield InputCase::query('GET /api/v1/admin/pickup-points', InputCase::STAFF, InputContractFixtures::NONE, 'query', $label, 'query=Kra', $invalid, [['query', $title]]);
        }

        $discountCode = 'Kod rabatowy musi być tekstem.';
        yield ValidatorRows::ofAnotherKind('GET /api/v1/guest-carts/{cartId}', null, 'guestCart', 'discountCode', 'discountCode=RABAT10', $discountCode);
        yield ValidatorRows::ofAnotherKind('GET /api/v1/me/cart', InputCase::CUSTOMER, InputContractFixtures::NONE, 'discountCode', 'discountCode=RABAT10', $discountCode);
    }
}
