<?php

declare(strict_types=1);

namespace App\Tests\Unit\Delivery\Application;

use App\Delivery\Application\Query\DeliveryOptionView;
use App\Delivery\Application\Query\DeliveryQuoteView;
use App\Delivery\Application\Query\QuoteDelivery;
use App\Delivery\Application\Query\QuoteDeliveryHandler;
use App\Tests\Unit\Delivery\DeliveryMethods;
use App\Tests\Unit\Delivery\InMemoryDeliveryMethodRepository;
use PHPUnit\Framework\TestCase;

/**
 * QuoteDelivery (docs/features/delivery/spec.md, W2): the active methods in their order, with the price and the
 * threshold Pricing quotes from and what an order copies.
 */
final class QuoteDeliveryHandlerTest extends TestCase
{
    private const string STANDARD = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8a01';
    private const string EXPRESS = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8a02';

    private InMemoryDeliveryMethodRepository $methods;

    protected function setUp(): void
    {
        $this->methods = new InMemoryDeliveryMethodRepository();
    }

    public function testEachActiveMethodHasItsPriceThresholdAndCopiesForTheOrderAndTheInactiveOnesAreLeftOut(): void
    {
        $this->methods->add(
            DeliveryMethods::stored(name: 'Wyłączony', price: 999, active: false, position: 1),
            DeliveryMethods::stored(name: 'Kurier standardowy', price: 1999, freeFrom: 29_900, position: 10, id: self::STANDARD, description: 'Dostawa w 2–3 dni robocze', template: 'https://tracking.example.com/{numer}'),
            DeliveryMethods::stored(name: 'Kurier ekspresowy', price: 999, position: 20, id: self::EXPRESS),
        );

        self::assertEquals(
            new DeliveryQuoteView([
                new DeliveryOptionView(self::STANDARD, 'Kurier standardowy', 'Dostawa w 2–3 dni robocze', 'https://tracking.example.com/{numer}', 1999, 29_900),
                new DeliveryOptionView(self::EXPRESS, 'Kurier ekspresowy', '', null, 999, null),
            ]),
            $this->quote(),
        );
    }

    public function testWithoutActiveMethodsTheListIsEmpty(): void
    {
        $this->methods->add(DeliveryMethods::stored(active: false));

        self::assertEquals(new DeliveryQuoteView([]), $this->quote());
    }

    public function testTheMethodsAreInTheOrderOfTheirPositionThenOfTheirName(): void
    {
        $this->methods->add(
            DeliveryMethods::stored(name: 'Zeta', position: 20),
            DeliveryMethods::stored(name: 'Łódka', position: 10),
            DeliveryMethods::stored(name: 'beta', position: 10),
            DeliveryMethods::stored(name: 'Lato', position: 10),
            DeliveryMethods::stored(name: 'Alfa', position: 30),
            DeliveryMethods::stored(name: 'Omega', position: 0),
        );

        self::assertSame(
            ['Omega', 'beta', 'Lato', 'Łódka', 'Zeta', 'Alfa'],
            array_map(static fn (DeliveryOptionView $option): string => $option->name, $this->quote()->options),
        );
    }

    private function quote(): DeliveryQuoteView
    {
        return new QuoteDeliveryHandler($this->methods)(new QuoteDelivery());
    }
}
