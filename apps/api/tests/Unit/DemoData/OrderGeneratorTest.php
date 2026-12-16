<?php

declare(strict_types=1);

namespace App\Tests\Unit\DemoData;

use App\DemoData\Accounts\AccountGenerator;
use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Identity\StaffPlan;
use App\DemoData\Orders\OrderGenerator;
use App\DemoData\Orders\OrderSpec;
use App\DemoData\Orders\ReturnSpec;
use App\DemoData\Pricing\DiscountCodePlan;
use App\DemoData\Pricing\DiscountCodeSpec;
use App\DemoData\Profile\DemoProfile;
use App\DemoData\Profile\RunContext;
use App\Ordering\Domain\AccessToken;
use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\Currency;
use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderDelivery;
use App\Ordering\Domain\OrderDeliveryShare;
use App\Ordering\Domain\OrderNumber;
use App\Ordering\Domain\OrderPickupPoint;
use App\Ordering\Domain\PaymentState;
use App\Ordering\Domain\TrackingNumber;
use App\Pricing\Domain\Basket\BasketDeliveryOption;
use App\Pricing\Domain\Basket\BasketLine;
use App\Pricing\Domain\Basket\BasketPrice;
use App\Pricing\Domain\Basket\BasketPromotion;
use App\Pricing\Domain\Basket\BasketQuote;
use App\Pricing\Domain\DiscountCode\DiscountCode;
use App\Pricing\Domain\DiscountCode\DiscountCodeId;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Price\PriceBreakdown;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Price\VariantPrice;
use App\Pricing\Domain\Promotion\EffectivePrice;
use App\Pricing\Domain\Tax\PolishVatRates;
use App\Pricing\Domain\Tax\TaxClass;
use App\Shared\Domain\Nip;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The orders of the profile small as a pure function of the seed, the anchor and the index, over the catalog the earlier
 * products step generates (the oracle GeneratedOrderCatalog holds all of it): numbers and times, lines priced by the rules of Pricing, statuses by age with
 * a history in order, payments, codes and the distributions of the specification.
 */
final class OrderGeneratorTest extends TestCase
{
    private const string NAMESPACE = '8d3b6f1e-5a27-4c90-b1e4-7f02a96c35d8';
    private const string ANCHOR = '2026-11-17T00:00:00Z';
    private const int ORDERS = 5_000;

    private static ?GeneratedOrderCatalog $catalog = null;
    /** @var list<OrderSpec>|null */
    private static ?array $orders = null;

    /**
     * The catalog and the orders are kept for the tests of this class only: the suite runs in one process.
     */
    public static function tearDownAfterClass(): void
    {
        self::$catalog = null;
        self::$orders = null;
        gc_collect_cycles();
        // The memory manager keeps the freed chunks of the catalog otherwise, and the suite runs in one process.
        gc_mem_caches();
        parent::tearDownAfterClass();
    }

    private static function context(): RunContext
    {
        return new RunContext(new DemoProfile('small', 20, 1_000, 2_000, self::ORDERS, 5), self::NAMESPACE, 500, new \DateTimeImmutable(self::ANCHOR));
    }

    private static function directory(): string
    {
        return \dirname(__DIR__, 3).'/fixtures/demo-data';
    }

    private static function generator(): OrderGenerator
    {
        return OrderGenerator::forRun(new Dictionaries(self::directory()), new PersonDictionaries(self::directory()), self::context());
    }

    private static function catalog(): GeneratedOrderCatalog
    {
        return self::$catalog ??= new GeneratedOrderCatalog(self::context());
    }

    /**
     * @return list<OrderSpec>
     */
    private static function orders(): array
    {
        if (null === self::$orders) {
            $generator = self::generator();
            $orders = [];
            for ($part = 0; $part < $generator->parts(); ++$part) {
                array_push($orders, ...$generator->part($part));
            }
            self::$orders = $orders;
        }

        return self::$orders;
    }

    /**
     * The values of an order that come from the seed: everything but the guest token and the idempotency keys.
     *
     * @return array<string, mixed>
     */
    private static function seeded(OrderSpec $order): array
    {
        $values = get_object_vars($order);
        unset($values['accessToken'], $values['idempotencyKey']);
        $values['payment'] = null === $order->payment ? null : array_diff_key(get_object_vars($order->payment), ['idempotencyKey' => true]);
        $values['refundPayments'] = array_map(static fn ($payment): array => array_diff_key(get_object_vars($payment), ['idempotencyKey' => true]), $order->refundPayments);

        $decoded = json_decode(json_encode($values, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testThereIsOneOrderPerIndexInPartsOfTheFixedSize(): void
    {
        $orders = self::orders();

        self::assertSame(10, self::generator()->parts());
        self::assertCount(self::ORDERS, $orders);
        foreach ($orders as $position => $order) {
            self::assertSame($position, $order->index);
            self::assertSame(OrderNumber::fromSequence(OrderNumber::FIRST + $position)->toString(), $order->number);
        }
    }

    public function testAPartIsAPureFunctionOfTheSeedExceptTheTokensAndTheKeys(): void
    {
        $first = self::generator()->part(3);
        $second = self::generator()->part(3);

        self::assertSame(array_map(self::seeded(...), $first), array_map(self::seeded(...), $second));
        foreach ($first as $position => $order) {
            $again = $second[$position];
            self::assertNotSame($order->idempotencyKey, $again->idempotencyKey);
            IdempotencyKey::fromString($order->idempotencyKey);
            if (null !== $order->accessToken) {
                self::assertNotSame($order->accessToken, $again->accessToken);
                AccessToken::fromString($order->accessToken);
            }
            if (null !== $order->payment) {
                self::assertNotSame($order->payment->idempotencyKey, $again->payment?->idempotencyKey);
            }
        }
    }

    public function testTheTimesAndTheNumbersGrowWithTheIndexInsideTheHistoryAndNoOrderIsNew(): void
    {
        $anchor = new \DateTimeImmutable(self::ANCHOR);
        $previous = null;
        foreach (self::orders() as $order) {
            self::assertNotSame('new', $order->status);
            self::assertGreaterThanOrEqual($anchor->modify('-1095 days'), $order->placedAt);
            if (null !== $previous) {
                self::assertGreaterThanOrEqual($previous, $order->placedAt);
            }
            $previous = $order->placedAt;
            self::assertEquals($order->placedAt->modify(Order::PAYMENT_TIME), $order->paymentDeadline, 'The deadline of Ordering.');
            foreach ($order->history as $change) {
                self::assertLessThan($anchor, $change->occurredAt);
            }
        }
    }

    public function testTheLinesAreVariantsOfProductsPublishedBeforeThePlacementAtTheirEffectivePrice(): void
    {
        $catalog = self::catalog();
        foreach (self::orders() as $order) {
            self::assertGreaterThanOrEqual(1, \count($order->lines));
            self::assertLessThanOrEqual(4, \count($order->lines));
            $variants = [];
            foreach ($order->lines as $position => $line) {
                self::assertSame($position, $line->position);
                self::assertGreaterThanOrEqual(1, $line->quantity);
                self::assertLessThanOrEqual(3, $line->quantity);
                $product = $catalog->productById($line->productId);
                self::assertSame('published', $product->status);
                self::assertLessThan($order->placedAt, $product->firstPublishedAt);
                $variants[] = $line->variantId;

                $price = $catalog->timeline($line->variantId)->effectiveAt($order->placedAt);
                self::assertNotNull($price);
                self::assertSame($price->effective->amount(), $line->unitGross, $order->number);
                $unit = PriceBreakdown::fromGross($price->effective, $price->rate);
                self::assertSame([$unit->net()->amount(), $unit->vat()->amount(), $price->rate->basisPoints()], [$line->unitNet, $line->unitVat, $line->vatRateBp]);
                self::assertSame($price->promotion?->id, $line->promotionId);
                self::assertSame($price->promotion?->name, $line->promotionName);
                self::assertSame($price->promotion?->benefit->percentOff()?->value(), $line->promotionPercentOff);
                self::assertSame($price->promotion?->benefit->amountOff(), $line->promotionAmountOff);
                self::assertSame(null === $price->promotion ? null : $price->regular->amount(), $line->regularUnitGross);
                self::assertSame($product->taxClass, $line->taxClass);
                $sku = array_values(array_filter($product->variants, static fn ($variant): bool => $variant->id === $line->variantId))[0]->sku;
                self::assertSame($sku, $line->sku, 'A line copies the SKU of its variant.');
            }
            self::assertSame(\count($variants), \count(array_unique($variants)), 'A variant is on one line of an order.');
        }
    }

    public function testTheAmountsAreTheOnesOfTheQuoteOfPricingWithTheCode(): void
    {
        $codes = [];
        foreach (new DiscountCodePlan(self::NAMESPACE, new \DateTimeImmutable(self::ANCHOR))->codes() as $code) {
            $codes[$code->code->toString()] = $code;
        }
        $rates = new PolishVatRates();
        $withCode = 0;
        foreach (self::orders() as $order) {
            $lines = [];
            $prices = [];
            foreach ($order->lines as $line) {
                $lines[] = BasketLine::of(VariantId::fromString($line->variantId), $line->quantity);
                $regular = $line->regularUnitGross ?? $line->unitGross;
                $catalogPrice = VariantPrice::reconstitute(VariantId::fromString($line->variantId), PriceBreakdown::fromGross(GrossPrice::pln($regular), $rates->rateFor(TaxClass::fromString($line->taxClass))), TaxClass::fromString($line->taxClass), 1, $order->placedAt);
                $spec = self::catalog()->timeline($line->variantId)->effectiveAt($order->placedAt)?->promotion;
                self::assertSame($spec?->id, $line->promotionId);
                $effective = EffectivePrice::of($catalogPrice, $rates, null === $spec ? [] : [$spec->catalogPromotion()]);
                self::assertNotNull($effective);
                $promotion = null === $spec ? null : new BasketPromotion($spec->catalogPromotion(), $spec->name);
                $prices[$line->variantId] = new BasketPrice($effective, TaxClass::fromString($line->taxClass), $promotion);
            }
            $code = null === $order->discountCode ? null : self::aggregate($codes[$order->discountCode]);
            $method = self::methodOf($order);
            $quote = BasketQuote::of($lines, $prices, [], $code, 0, [new BasketDeliveryOption($order->delivery->methodId, $method['priceGross'], $method['freeFromGross'] ?? null)], $order->placedAt);

            self::assertNull($quote->rejection(), $order->number);
            self::assertSame($quote->discountGross()->amount(), $order->discountGross ?? 0);
            // The total of the order is the goods of the quote and the delivery at the cost the quote gives the method.
            self::assertSame(
                [$quote->net()->amount() + $order->delivery->net, $quote->vat()->amount() + $order->delivery->vat, $quote->gross()->amount() + $order->delivery->gross],
                [$order->totalNet, $order->totalVat, $order->totalGross],
            );
            self::assertSame($quote->deliveries()[0]->costGross, $order->delivery->gross, $order->number);
            self::assertSame($quote->deliveries()[0]->totalGross, $order->totalGross, $order->number);
            foreach ($quote->lines() as $position => $quoted) {
                $line = $order->lines[$position];
                self::assertSame(
                    [$quoted->discount()->amount(), $quoted->amounts()->net()->amount(), $quoted->amounts()->vat()->amount(), $quoted->amounts()->gross()->amount(), $quoted->unit()->gross()->amount()],
                    [$line->discountGross, $line->lineNet, $line->lineVat, $line->lineGross, $line->unitGross],
                    $order->number,
                );
            }
            if (null !== $order->discountCode) {
                ++$withCode;
                self::assertSame($codes[$order->discountCode]->id, $order->codeUsage?->codeId);
                self::assertSame($codes[$order->discountCode]->value->kind()->value, $order->discountKind);
                self::assertSame($codes[$order->discountCode]->value->value(), $order->discountValue);
                self::assertEquals($order->placedAt, $order->codeUsage->usedAt);
            } else {
                self::assertNull($order->codeUsage);
            }
        }
        self::assertGreaterThan(0, $withCode);
    }

    /**
     * The method of the fixture an order copied (the generator takes its id from the seed: the test finds it by name).
     *
     * @return array{name: string, priceGross: int, freeFromGross?: int, trackingUrlTemplate?: string, kind?: string}
     */
    private static function methodOf(OrderSpec $order): array
    {
        $methods = Yaml::parseFile(self::directory().'/../delivery-methods.yaml');
        self::assertIsArray($methods);
        foreach ($methods as $method) {
            if (\is_array($method) && ($method['name'] ?? null) === $order->delivery->methodName) {
                /** @var array{name: string, priceGross: int, freeFromGross?: int, trackingUrlTemplate?: string, kind?: string} $method */
                return $method;
            }
        }
        self::fail('The order '.$order->number.' has a method that is not in fixtures/delivery-methods.yaml.');
    }

    /**
     * Every order has the copy of a method of the fixture as PlaceOrder makes it: the name and the template of the method,
     * its cost shared out over the VAT rates of the goods so that the delivery is valid for the aggregate, a free one
     * (over the threshold) with no share; the shares of the Pricing rule (the quote of the test above gives the cost).
     */
    public function testTheDeliveryIsTheCopyOfAMethodOfTheFixtureAsTheAggregateKeepsIt(): void
    {
        $free = $paid = 0;
        foreach (self::orders() as $order) {
            $method = self::methodOf($order);
            $delivery = $order->delivery;
            self::assertSame($method['trackingUrlTemplate'] ?? null, $delivery->trackingUrlTemplate);
            $shares = array_map(static fn (array $share): OrderDeliveryShare => OrderDeliveryShare::of($share['rateBp'], $share['gross'], $share['net'], $share['vat'], Currency::PLN), $delivery->shares);
            // OrderDelivery refuses shares that are not the cost; a share is at the rate of a line (Order::place).
            $copy = OrderDelivery::of($delivery->methodId, $delivery->methodName, $delivery->trackingUrlTemplate, $delivery->gross, $shares, Currency::PLN);
            self::assertSame([$delivery->net, $delivery->vat], [$copy->net()->amount(), $copy->vat()->amount()]);
            $rates = array_map(static fn ($line): int => $line->vatRateBp, $order->lines);
            foreach ($delivery->shares as $share) {
                self::assertContains($share['rateBp'], $rates, $order->number);
            }
            self::assertSame([] === $delivery->shares, 0 === $delivery->gross);
            0 === $delivery->gross ? ++$free : ++$paid;
            // The refund of a cancellation is the total with the delivery; so is the payment (the returns: see the test of the returns).
            if (null !== $order->refundAmount) {
                self::assertSame($order->totalGross, $order->refundAmount, $order->number);
            }
            if (null !== $order->payment) {
                self::assertSame($order->totalGross, $order->payment->amount, $order->number);
            }
        }
        self::assertGreaterThan(0, $free, 'No order over the free delivery threshold.');
        self::assertGreaterThan(0, $paid);
    }

    public function testAnOrderToAPickupPointHasACopyOfThePointAndBillingDetailsInsteadOfAnAddressTheOthersNone(): void
    {
        $pickup = 0;
        foreach (self::orders() as $order) {
            $delivery = $order->delivery;
            $toPickupPoint = 'pickup_point' === (self::methodOf($order)['kind'] ?? 'courier');
            self::assertSame($toPickupPoint, null !== $delivery->pickupPoint, $order->number);
            $company = 'company' === ($delivery->billing['type'] ?? null);
            self::assertSame($toPickupPoint || $company, null !== $delivery->billing, $order->number);
            if (null === $delivery->pickupPoint || null === $delivery->billing) {
                continue;
            }
            ++$pickup;
            $point = OrderPickupPoint::of(...$delivery->pickupPoint);
            self::assertSame([$order->postalCode, $order->city], [$point->postalCode(), $point->city()], 'The point is in the city of the contact.');
            GeneratedText::assertInTheFormOfTheRule($point->name(), 'point of '.$order->number);
            if (!$company) {
                self::assertSame(['person', $order->fullName, null, $order->street, $order->postalCode, $order->city], array_values($delivery->billing));
            }
        }
        self::assertGreaterThan(0, $pickup);
    }

    public function testAboutATenthOfTheAccountsAndOfTheGuestOrdersAreCompaniesAndAnAccountHasOneCompanyInAllItsOrders(): void
    {
        $accounts = new AccountGenerator(self::NAMESPACE, new PersonDictionaries(self::directory()));
        $ids = [];
        for ($number = 1; $number <= 1_000; ++$number) {
            $ids[$accounts->customerId($number)] = $number;
        }
        /** @var array<string, array<string, mixed>|null> $byAccount */
        $byAccount = [];
        $guests = $guestCompanies = $companyOrders = 0;
        foreach (self::orders() as $order) {
            $billing = $order->delivery->billing;
            if (null !== $billing && 'company' === $billing['type']) {
                // The rules of the checkout, whatever the method: the same normalisation, a NIP of ten digits with the checksum.
                $details = BillingDetails::of(...$billing);
                self::assertSame($billing, ['type' => $details->type(), 'name' => $details->name(), 'nip' => $details->nip(), 'street' => $details->street(), 'postalCode' => $details->postalCode(), 'city' => $details->city()], $order->number);
                self::assertNotNull(Nip::digits((string) $billing['nip']), $order->number);
                // In the city of the person: a customer may ship elsewhere, to another of its addresses.
                $person = null === $order->customerId ? $accounts->person('guest', OrderNumber::FIRST + $order->index) : $accounts->customer($ids[$order->customerId])->person;
                self::assertSame([$person->postalCode, $person->city], [$billing['postalCode'], $billing['city']]);
                ++$companyOrders;
            }
            if ('guest' === $order->ownerType) {
                ++$guests;
                $guestCompanies += null !== $billing && 'company' === $billing['type'] ? 1 : 0;
                continue;
            }
            $key = (string) $order->customerId;
            self::assertArrayHasKey($key, $ids);
            $company = null !== $billing && 'company' === $billing['type'] ? $billing : null;
            if (\array_key_exists($key, $byAccount)) {
                self::assertSame($byAccount[$key], $company, 'An account has one company in all its orders: '.$order->number);
            }
            $byAccount[$key] = $company;
        }
        self::assertGreaterThan(0, $companyOrders);
        $companies = \count(array_filter($byAccount));
        self::assertEqualsWithDelta(0.10, $companies / \count($byAccount), 0.04, 'About a tenth of the accounts that ordered are companies.');
        self::assertEqualsWithDelta(0.10, $guestCompanies / $guests, 0.03, 'About a tenth of the orders of guests are of a company.');
    }

    public function testAShippedOrderOfAMethodWithATemplateHasAValidTrackingNumberTheOthersNone(): void
    {
        $tracked = 0;
        foreach (self::orders() as $order) {
            $shipped = null !== $order->shippedAt;
            if ($shipped && null !== $order->delivery->trackingUrlTemplate) {
                self::assertNotNull($order->delivery->trackingNumber, $order->number);
                self::assertSame($order->delivery->trackingNumber, TrackingNumber::fromString($order->delivery->trackingNumber)->toString());
                ++$tracked;
            } else {
                self::assertNull($order->delivery->trackingNumber, $order->number);
            }
        }
        self::assertGreaterThan(0, $tracked);
    }

    /**
     * The rule of Order::paymentState() on the cycle of each order; the aggregate itself is compared in OrderStepsTest.
     */
    public function testThePaymentStateFollowsTheStatusAndTheRefunds(): void
    {
        $states = [];
        foreach (self::orders() as $order) {
            $returned = null !== $order->returnedAt;
            $pendingReturns = array_filter($order->returns, static fn (ReturnSpec $return): bool => null === $return->refundCompletedAt);
            $pending = (null !== $order->refundAmount && null === $order->refundCompletedAt) || [] !== $pendingReturns;
            $expected = match (true) {
                $pending => PaymentState::RefundPending,
                null === $order->paidAt => PaymentState::Unpaid,
                null !== $order->refundAmount || $returned => PaymentState::Refunded,
                [] !== $order->returns => PaymentState::PartiallyRefunded,
                default => PaymentState::Paid,
            };
            self::assertSame($expected->value, $order->paymentState, $order->number.' '.$order->status);
            $states[] = $order->paymentState;
            if ($returned) {
                self::assertContains($order->paymentState, ['refund_pending', 'refunded']);
            }
        }
        $states = array_values(array_unique($states));
        sort($states);
        self::assertSame(['paid', 'partially_refunded', 'refund_pending', 'refunded', 'unpaid'], $states);
    }

    public function testThePaymentStateRuleOfEachCase(): void
    {
        $at = new \DateTimeImmutable(self::ANCHOR);
        self::assertSame(PaymentState::Awaiting, OrderGenerator::paymentStateOf('new', null, null, null, 0, 0));
        self::assertSame(PaymentState::RefundPending, OrderGenerator::paymentStateOf('cancelled', $at, 100, null, 0, 0));
        self::assertSame(PaymentState::RefundPending, OrderGenerator::paymentStateOf('returned', $at, null, null, 2, 1));
        self::assertSame(PaymentState::RefundPending, OrderGenerator::paymentStateOf('delivered', $at, null, null, 1, 1));
        self::assertSame(PaymentState::Unpaid, OrderGenerator::paymentStateOf('cancelled', null, null, null, 0, 0));
        self::assertSame(PaymentState::Paid, OrderGenerator::paymentStateOf('delivered', $at, null, null, 0, 0));
        self::assertSame(PaymentState::Refunded, OrderGenerator::paymentStateOf('cancelled', $at, 100, $at, 0, 0));
        self::assertSame(PaymentState::Refunded, OrderGenerator::paymentStateOf('returned', $at, null, null, 2, 0));
        self::assertSame(PaymentState::PartiallyRefunded, OrderGenerator::paymentStateOf('delivered', $at, null, null, 1, 0));
    }

    /**
     * The returns follow the rules of Order::registerReturn() (the aggregate itself is compared in OrderStepsTest): the
     * pieces of a line never pass its quantity, the refund of each is the value after it less before it with the
     * delivery in the return that closes the order, which is `returned` only then; the refund is settled by support at
     * the latest two days past its term, the restock by the warehouse (none for a complaint). An accepted request points
     * at its return, an open one waits; the payments marked for a refund are a late payment of an expired order or a
     * second payment of a paid one. The data have each case.
     */
    public function testTheReturnsTheRequestsAndTheMarkedPaymentsFollowTheRulesOfTheAggregates(): void
    {
        $accounts = new AccountGenerator(self::NAMESPACE, new PersonDictionaries(self::directory()));
        $staff = [];
        for ($number = 1; $number <= 20; ++$number) {
            $account = $accounts->staff($number);
            $staff[$account->id] = [$account->username, self::held($accounts, $number)];
        }
        $anchor = new \DateTimeImmutable(self::ANCHOR);
        $seen = ['partial' => 0, 'second' => 0, 'pending' => 0, 'late' => 0, 'restocked' => 0, 'notRestocked' => 0, 'submitted' => 0, 'rejected' => 0, 'accepted' => 0, 'paid_after_deadline' => 0, 'duplicate' => 0];
        foreach (self::orders() as $order) {
            $returned = array_fill(0, \count($order->lines), 0);
            $refunds = 0;
            $byId = [];
            foreach ($order->returns as $i => $return) {
                self::assertSame($i + 1, $return->sequence);
                self::assertNotNull($order->deliveredAt);
                self::assertGreaterThan($order->deliveredAt, $return->registeredAt);
                self::assertLessThan($anchor, $return->registeredAt);
                self::assertHolds($staff[$return->staffId][1], [StaffPlan::RETURN], $order->number);
                $closing = true;
                $refund = 0;
                foreach ($order->lines as $position => $line) {
                    $now = array_sum(array_column(array_filter($return->lines, static fn (array $piece): bool => $piece['variantId'] === $line->variantId), 'quantity'));
                    $value = static fn (int $pieces): int => intdiv(2 * $line->lineGross * $pieces + $line->quantity, 2 * $line->quantity);
                    $refund += $value($returned[$position] + $now) - $value($returned[$position]);
                    $returned[$position] += $now;
                    self::assertLessThanOrEqual($line->quantity, $returned[$position]);
                    $closing = $closing && $returned[$position] === $line->quantity;
                }
                self::assertSame($closing, $return->deliveryReturned, $order->number);
                self::assertSame($refund + ($closing ? $order->delivery->gross : 0), $return->refundAmount, $order->number);
                $refunds += $return->refundAmount;
                self::assertEquals($return->registeredAt->modify(Order::REFUND_TIME), $return->refundDueAt);
                self::assertSettled($return->registeredAt, $return->refundCompletedAt, $return->refundCompletedById, $return->refundCompletedByUsername, [StaffPlan::REFUNDS], $staff);
                if (null === $return->restockedAt) {
                    self::assertNull($return->restockLines);
                    ++$seen['notRestocked'];
                } else {
                    self::assertGreaterThan($return->registeredAt, $return->restockedAt);
                    self::assertLessThan($anchor, $return->restockedAt);
                    self::assertHolds($staff[(string) $return->restockedById][1], [StaffPlan::RESTOCK]);
                    ++$seen['restocked'];
                }
                $byId[$return->id] = $return;
                $seen['partial'] += $closing ? 0 : 1;
                $seen['second'] += $i > 0 ? 1 : 0;
                $seen['pending'] += null === $return->refundCompletedAt ? 1 : 0;
                $seen['late'] += null !== $return->refundCompletedAt && $return->refundCompletedAt > $return->refundDueAt ? 1 : 0;
            }
            $whole = [] !== $order->returns && $order->returns[\count($order->returns) - 1]->deliveryReturned;
            self::assertSame($whole ? 'returned' : null, 'returned' === $order->status ? 'returned' : null, $order->number);
            self::assertEquals($whole ? $order->returns[\count($order->returns) - 1]->registeredAt : null, $order->returnedAt);
            self::assertLessThanOrEqual($order->totalGross, $refunds);

            // The requests are numbered in the order they come in.
            $times = array_map(static fn ($request): int => $request->submittedAt->getTimestamp(), $order->requests);
            self::assertSame($times, array_values(array_unique($times)), $order->number);
            $sorted = $times;
            sort($sorted);
            self::assertSame($sorted, $times, $order->number);
            foreach ($order->requests as $request) {
                self::assertNotNull($order->deliveredAt);
                self::assertGreaterThan($order->deliveredAt, $request->submittedAt);
                self::assertLessThan($anchor, $request->submittedAt);
                self::assertNotSame([], $request->lines);
                ++$seen[$request->status];
                if ('accepted' === $request->status) {
                    $return = $byId[(string) $request->returnId] ?? null;
                    self::assertNotNull($return, $order->number);
                    self::assertSame($request->id, $return->requestId);
                    self::assertSame($return->lines, $request->lines);
                    self::assertEquals($return->registeredAt, $request->decidedAt);
                    self::assertSame('complaint' === $request->kind ? [] : $return->lines, $return->restockLines ?? ('complaint' === $request->kind ? [] : $return->lines));
                } elseif ('rejected' === $request->status) {
                    self::assertNotNull($request->rejectionReason);
                    self::assertGreaterThan($request->submittedAt, $request->decidedAt);
                    self::assertLessThan($anchor, $request->decidedAt);
                } else {
                    self::assertNull($request->decidedAt);
                }
            }
            self::assertSame(array_map(static fn (ReturnSpec $return): ?string => $return->requestId, $order->returns), array_values(array_map(static fn ($request): string => $request->id, array_filter($order->requests, static fn ($request): bool => 'accepted' === $request->status))));

            foreach ($order->refundPayments as $payment) {
                self::assertSame($order->totalGross, $payment->amount);
                self::assertNotSame($order->paymentId, $payment->id);
                self::assertLessThan($anchor, $payment->executedAt);
                self::assertGreaterThan($payment->createdAt, $payment->executedAt);
                if ('paid_after_deadline' === $payment->refundRequiredReason) {
                    self::assertSame('payment_timeout', $order->cancellationReason);
                    self::assertGreaterThan($order->cancelledAt, $payment->executedAt);
                } else {
                    self::assertSame('duplicate', $payment->refundRequiredReason);
                    self::assertNotNull($order->payment);
                    self::assertNotSame($order->payment->provider, $payment->provider);
                }
                self::assertSettled($payment->executedAt, $payment->refundCompletedAt, $payment->refundCompletedById, $payment->refundCompletedByUsername, [StaffPlan::REFUNDS], $staff, '+30 days');
                ++$seen[(string) $payment->refundRequiredReason];
            }
        }
        foreach ($seen as $case => $count) {
            self::assertGreaterThan(0, $count, 'No case: '.$case);
        }
    }

    public function testTheHistoryFollowsTheColumnsWithTheActorsAllowedForEachTransition(): void
    {
        $accounts = new AccountGenerator(self::NAMESPACE, new PersonDictionaries(self::directory()));
        $staff = [];
        for ($number = 1; $number <= 20; ++$number) {
            $account = $accounts->staff($number);
            $staff[$account->id] = [$account->username, self::held($accounts, $number)];
        }
        $allowed = ['shipped' => [StaffPlan::FULFIL], 'delivered' => [StaffPlan::FULFIL], 'cancelled' => [StaffPlan::CANCEL], 'returned' => [StaffPlan::RETURN]];

        foreach (self::orders() as $order) {
            $history = $order->history;
            self::assertSame([null, 'new', 'customer'], [$history[0]->from, $history[0]->to, $history[0]->actorType]);
            self::assertEquals($order->placedAt, $history[0]->occurredAt);
            self::assertSame($order->status, $history[\count($history) - 1]->to);
            foreach ($history as $position => $change) {
                self::assertSame($position, $change->position);
                if ($position > 0) {
                    self::assertSame($history[$position - 1]->to, $change->from);
                    self::assertGreaterThan($history[$position - 1]->occurredAt, $change->occurredAt);
                }
                if ('staff' === $change->actorType) {
                    self::assertArrayHasKey((string) $change->staffId, $staff);
                    self::assertSame($staff[(string) $change->staffId][0], $change->staffUsername);
                    self::assertHolds($staff[(string) $change->staffId][1], $allowed[$change->to], $order->number.' '.$change->to);
                } else {
                    self::assertNull($change->staffId);
                }
            }
            // A save per step: the history, the settled refund of a cancellation, and of each return its registration
            // (when it does not close the order, the history has it), its settled refund and its restock.
            $returnSaves = array_sum(array_map(static fn (ReturnSpec $return): int => ($return->deliveryReturned ? 0 : 1) + (null === $return->refundCompletedAt ? 0 : 1) + (null === $return->restockedAt ? 0 : 1), $order->returns));
            self::assertSame(\count($history) + (null === $order->refundCompletedAt ? 0 : 1) + $returnSaves, $order->version);
            $this->assertColumnsMatchTheHistory($order, [StaffPlan::REFUNDS], $staff);
        }
    }

    /**
     * @param list<string>                               $refundRoles the permissions of the settling actor
     * @param array<string, array{string, list<string>}> $staff
     */
    private function assertColumnsMatchTheHistory(OrderSpec $order, array $refundRoles, array $staff): void
    {
        $at = [];
        foreach ($order->history as $change) {
            $at[$change->to] = $change;
        }
        $paid = $at['paid'] ?? null;
        self::assertEquals($paid?->occurredAt, $order->paidAt);
        self::assertSame('system', $paid->actorType ?? 'system');
        self::assertEquals($at['shipped']->occurredAt ?? null, $order->shippedAt);
        self::assertEquals($at['delivered']->occurredAt ?? null, $order->deliveredAt);
        self::assertEquals($at['returned']->occurredAt ?? null, $order->returnedAt);
        self::assertEquals($at['cancelled']->occurredAt ?? null, $order->cancelledAt);

        if ('cancelled' === $order->status) {
            $byStaff = null !== $order->paidAt;
            self::assertSame($byStaff ? 'staff' : 'payment_timeout', $order->cancellationReason);
            self::assertSame($byStaff ? 'staff' : 'system', $at['cancelled']->actorType);
            if (!$byStaff) {
                self::assertEquals($order->placedAt->modify(Order::PAYMENT_TIME)->modify(Order::DELIVERY_WINDOW), $order->cancelledAt, 'The expiry of Ordering.');
                if (null !== $order->codeUsage) {
                    self::assertEquals($order->cancelledAt, $order->codeUsage->releasedAt);
                }
            }
        } else {
            self::assertNull($order->cancellationReason);
            self::assertNull($order->codeUsage?->releasedAt);
        }

        self::assertSame(null !== $order->paidAt, null !== $order->payment);
        if (null !== $order->payment) {
            self::assertSame($order->totalGross, $order->payment->amount);
            self::assertEquals($order->paidAt, $order->payment->executedAt);
            self::assertSame($order->paymentId, $order->payment->id);
            self::assertContains($order->payment->provider, ['demo-transfer', 'demo-card']);
            self::assertGreaterThanOrEqual($order->placedAt, $order->payment->createdAt);
            self::assertLessThanOrEqual($order->paidAt, $order->payment->createdAt);
        }

        // The refund on the order is the one of a cancellation by staff; the refunds of the returns are on the returns.
        $refunded = 'staff' === $order->cancellationReason;
        self::assertSame($refunded ? $order->totalGross : null, $order->refundAmount);
        self::assertEquals($refunded ? $order->cancelledAt?->modify(Order::REFUND_TIME) : null, $order->refundDueAt);
        self::assertSettled($refunded ? $order->cancelledAt : null, $order->refundCompletedAt, $order->refundCompletedById, $order->refundCompletedByUsername, $refundRoles, $staff);
    }

    /**
     * A refund is settled by a staff member who may do it, after its start and before the anchor, at the latest 24 days
     * after its start (ten days past its term of a return or a cancellation) or 30 days for a payment marked for it.
     *
     * @param list<string>                               $roles the permissions of the actor
     * @param array<string, array{string, list<string>}> $staff
     */
    private static function assertSettled(?\DateTimeImmutable $from, ?\DateTimeImmutable $completedAt, ?string $by, ?string $username, array $roles, array $staff, string $latest = '+24 days'): void
    {
        if (null !== $completedAt) {
            self::assertNotNull($from);
            self::assertGreaterThan($from, $completedAt);
            self::assertLessThanOrEqual($from->modify($latest), $completedAt);
            self::assertLessThan(new \DateTimeImmutable(self::ANCHOR), $completedAt);
            self::assertHolds($staff[(string) $by][1], $roles);
            self::assertSame($staff[(string) $by][0], $username);
        } elseif (null !== $from) {
            self::assertGreaterThan(new \DateTimeImmutable(self::ANCHOR), $from->modify($latest), 'A refund older than its latest settlement is settled.');
        }
    }

    public function testTheCustomersAreGeneratedAccountsWithTheirDataAndTheGuestsHaveAnAddressOfTheirOrder(): void
    {
        $accounts = new AccountGenerator(self::NAMESPACE, new PersonDictionaries(self::directory()));
        $ids = [];
        for ($number = 1; $number <= 1_000; ++$number) {
            $ids[$accounts->customerId($number)] = $number;
        }
        $perCustomer = [];
        $shippedTo = [];
        foreach (self::orders() as $order) {
            self::assertMatchesRegularExpression('/@example\.(com|net|org)$/D', $order->email);
            if ('guest' === $order->ownerType) {
                self::assertNull($order->customerId);
                self::assertNotNull($order->accessToken);
                $person = $accounts->person('guest', OrderNumber::FIRST + $order->index);
                self::assertSame($person->email('g'.(OrderNumber::FIRST + $order->index)), $order->email);
                continue;
            }
            self::assertNull($order->accessToken);
            self::assertArrayHasKey((string) $order->customerId, $ids);
            $account = $accounts->customer($ids[(string) $order->customerId]);
            self::assertSame([$account->email, $account->person->fullName(), $account->person->phone], [$order->email, $order->fullName, $order->phone]);
            // The address of an order of a customer (the billing address of a pickup point order) is one of its addresses.
            self::assertContains(['street' => $order->street, 'postalCode' => $order->postalCode, 'city' => $order->city], $accounts->customerAddresses($ids[(string) $order->customerId]));
            $shippedTo[(string) $order->customerId][$order->street.'|'.$order->postalCode.'|'.$order->city] = true;
            $perCustomer[(string) $order->customerId] = ($perCustomer[(string) $order->customerId] ?? 0) + 1;
        }
        self::assertNotSame([], array_filter($shippedTo, static fn (array $addresses): bool => \count($addresses) > 1), 'Some customers ship to more than one address.');

        // A long tail: most customers with one to three orders, a few with more than fifty, some with none.
        $counts = array_values($perCustomer);
        self::assertNotSame([], $counts);
        self::assertLessThan(1_000, \count($counts), 'Some customers have no order.');
        self::assertGreaterThan(50, max($counts));
        self::assertLessThan(10, \count(array_filter($counts, static fn (int $count): bool => $count > 50)));
        self::assertGreaterThan(0.5, \count(array_filter($counts, static fn (int $count): bool => $count <= 3)) / \count($counts));
    }

    /**
     * The generator writes the contact and the address of an order by COPY, past the rule of texts: the name, the
     * street and the city are in the form the rule keeps (see GeneratedText).
     */
    public function testTheContactAndTheAddressOfTheOrdersAreInTheFormOfTheRule(): void
    {
        foreach (self::orders() as $order) {
            GeneratedText::assertInTheFormOfTheRule($order->fullName, 'full name of order '.$order->number);
            GeneratedText::assertInTheFormOfTheRule($order->street, 'street of order '.$order->number);
            GeneratedText::assertInTheFormOfTheRule($order->city, 'city of order '.$order->number);
        }
    }

    public function testTheDistributionsAreTheOnesOfTheSpecification(): void
    {
        $anchor = new \DateTimeImmutable(self::ANCHOR);
        $orders = self::orders();
        $total = \count($orders);
        $count = static fn (callable $filter, array $of): int => \count(array_filter($of, $filter));

        self::assertEqualsWithDelta(0.40, $count(static fn (OrderSpec $order): bool => 'guest' === $order->ownerType, $orders) / $total, 0.03);
        self::assertEqualsWithDelta(0.10, $count(static fn (OrderSpec $order): bool => null !== $order->discountCode, $orders) / $total, 0.04);
        self::assertEqualsWithDelta(0.06, $count(static fn (OrderSpec $order): bool => 'cancelled' === $order->status, $orders) / $total, 0.02);

        $old = array_filter($orders, static fn (OrderSpec $order): bool => $order->placedAt < $anchor->modify('-30 days'));
        self::assertGreaterThan(0.85, $count(static fn (OrderSpec $order): bool => 'delivered' === $order->status, $old) / \count($old));
        self::assertSame(0, $count(static fn (OrderSpec $order): bool => \in_array($order->status, ['paid', 'shipped'], true), $old));
        self::assertEqualsWithDelta(0.04, $count(static fn (OrderSpec $order): bool => 'returned' === $order->status, $old) / \count($old), 0.015);

        // The methods by their orderShare in fixtures/delivery-methods.yaml (65, 15, 8, 12 of 100); the inactive one takes none.
        $method = static fn (string $name): callable => static fn (OrderSpec $order): bool => $order->delivery->methodName === $name;
        self::assertEqualsWithDelta(0.65, $count($method('Kurier standardowy'), $orders) / $total, 0.03);
        self::assertEqualsWithDelta(0.15, $count($method('Kurier ekspresowy'), $orders) / $total, 0.03);
        self::assertEqualsWithDelta(0.08, $count($method('Kurier ekspresowy – dostawa w dniu zamówienia'), $orders) / $total, 0.03);
        self::assertEqualsWithDelta(0.12, $count($method('Odbiór w punkcie'), $orders) / $total, 0.03);
        self::assertSame(0, $count($method('Kurier – dostawa w sobotę'), $orders));

        $recent = array_filter($orders, static fn (OrderSpec $order): bool => $order->placedAt >= $anchor->modify('-2 days'));
        $statuses = array_count_values(array_map(static fn (OrderSpec $order): string => $order->status, $recent));
        self::assertArrayHasKey('paid', $statuses);
        self::assertArrayHasKey('shipped', $statuses);
        self::assertArrayNotHasKey('returned', $statuses);
    }

    private static function aggregate(DiscountCodeSpec $code): DiscountCode
    {
        return DiscountCode::reconstitute(DiscountCodeId::fromString($code->id), $code->code, $code->value, $code->minimumOrder, $code->period, $code->usageLimit, $code->enabled, $code->combinations, $code->createdAt, null, $code->createdAt, null, 1);
    }

    /**
     * @return list<string> the permissions of the operations of the history the staff number holds
     */
    private static function held(AccountGenerator $accounts, int $number): array
    {
        return array_values(array_filter(
            [StaffPlan::FULFIL, StaffPlan::RESTOCK, StaffPlan::CANCEL, StaffPlan::RETURN, StaffPlan::REFUNDS],
            static fn (string $permission): bool => $accounts->plan()->grants($number, $permission),
        ));
    }

    /**
     * @param list<string> $held
     * @param list<string> $required
     */
    private static function assertHolds(array $held, array $required, string $message = ''): void
    {
        self::assertSame([], array_values(array_diff($required, $held)), $message);
    }
}
