<?php

declare(strict_types=1);

namespace App\DemoTraffic;

use App\Cart\Application\CartRef;
use App\Cart\Application\Command\AddCartItem;
use App\Cart\Application\Command\CreateGuestCart;
use App\Cart\Application\Query\GetCart;
use App\Cart\Application\View\AppliedCartDiscount;
use App\Cart\Application\View\CartDeliveryOptionView;
use App\Cart\Application\View\CartView;
use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Application\Port\DemoOrderFlag;
use App\Payment\Application\Command\StartPayment;
use App\Payment\Application\PaymentAccess;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * A buyer of the demo traffic places an order the way the store does (docs/features/demo-traffic/spec.md, W2): a
 * cart, the cart read with the code, PlaceOrder with the total and lines the buyer saw, the flag `demo`, the start of
 * the payment. The payment itself is decided in a later run (Schedule::payments).
 */
final readonly class Shopper
{
    private const float CUSTOMER_SHARE = 0.60;
    private const float CODE_SHARE = 0.10;
    private const float LONG_TAIL_SHARE = 0.20;
    /** Weights of 1 to 4 lines and of 1 to 3 pieces of a line. */
    private const array LINE_WEIGHTS = [60, 25, 10, 5];
    private const array QUANTITY_WEIGHTS = [80, 15, 5];
    private const array PROVIDERS = ['demo-transfer', 'demo-card'];

    public function __construct(
        private Buses $buses,
        private Market $market,
        private DemoOrderFlag $demoFlag,
        private Connection $connection,
    ) {
    }

    /**
     * Places one order of the variants by a buyer of the history that ends at the moment.
     *
     * @param array<string, int> $variants quantities by variant
     */
    public function placeOrder(array $variants, \DateTimeImmutable $now, \DateTimeImmutable $history): void
    {
        $buyer = $this->market->returningBuyer(self::chance(self::CUSTOMER_SHARE), $history)
            ?? throw new Skipped('No buyer in the demo data.');
        $customerId = $buyer['customer_id'];

        // The cart, the order and its flag commit together: a refused order leaves nothing in the cart of a customer,
        // and a run stopped after the order never leaves it without the flag.
        /** @var PlacedOrder $placed */
        $placed = $this->connection->transactional(function () use ($customerId, $variants, $buyer, $now): PlacedOrder {
            if (null !== $customerId) {
                $cart = CartRef::customer($customerId);
                // A demo customer someone signed in as keeps the cart: the simulator never takes it over.
                if ([] !== $this->cart($cart, null)->lines) {
                    throw new Skipped('The cart of the customer is not empty.');
                }
            } else {
                /** @var CartView $created */
                $created = $this->buses->command(new CreateGuestCart());
                $cart = CartRef::guest((string) $created->id);
            }
            foreach ($variants as $variantId => $quantity) {
                $this->buses->command(new AddCartItem($cart, $variantId, $quantity));
            }

            $code = self::chance(self::CODE_SHARE) ? $this->market->activeCode($now) : null;
            $view = $this->cart($cart, $code);
            if (null !== $code && !$view->discount instanceof AppliedCartDiscount) {
                // A code the cart does not take (minimum value, limit): the buyer goes on without it.
                $code = null;
                $view = $this->cart($cart, null);
            }
            $option = $this->option($view, $buyer['delivery_method_id'], null !== $buyer['street'])
                ?? throw new Skipped('No delivery method for the cart.');
            $toPoint = 'pickup_point' === $option->kind;
            $pickupPoint = $toPoint ? ($this->market->pickupPoint() ?? throw new Skipped('No pickup point.')) : null;

            /** @var PlacedOrder $placed */
            $placed = $this->buses->command(new PlaceOrder(
                cart: null !== $customerId ? CartReference::customer($customerId) : CartReference::guest((string) $cart->cartId),
                email: $buyer['email'],
                fullName: $buyer['full_name'],
                phone: $buyer['phone'],
                street: $toPoint ? null : $buyer['street'],
                postalCode: $toPoint ? null : $buyer['postal_code'],
                city: $toPoint ? null : $buyer['city'],
                deliveryMethodId: $option->methodId,
                expectedTotalGross: $option->totalGross,
                expectedLines: array_map(static fn ($line): array => ['variantId' => $line->variantId, 'quantity' => $line->quantity], $view->lines),
                idempotencyKey: Market::ORDER_KEY_PREFIX.Uuid::v4()->toRfc4122(),
                discountCode: $code,
                // Each buyer is its own client, so the limits of unpaid orders per address count it alone.
                clientAddress: 'demo-traffic:'.$buyer['email'],
                billingDetails: self::billing($buyer, $toPoint),
                pickupPointId: $pickupPoint,
            ));
            $this->demoFlag->mark($placed->order->orderId);

            return $placed;
        });
        $order = $placed->order;

        $this->buses->command(new StartPayment(
            $order->orderId,
            null !== $customerId ? PaymentAccess::customer($customerId) : PaymentAccess::guest((string) $order->accessToken),
            self::PROVIDERS[random_int(0, 1)],
            Uuid::v4()->toRfc4122(),
        ));
    }

    /**
     * What a buyer wants: the bestsellers of the end of the history and some of the long tail, in stock or not.
     *
     * @return array<string, int> quantities by variant
     */
    public function chooseVariants(\DateTimeImmutable $history): array
    {
        $variants = [];
        $lines = self::weighted(self::LINE_WEIGHTS);
        for ($attempt = 0; \count($variants) < $lines && $attempt < 3 * $lines; ++$attempt) {
            $variantId = self::chance(self::LONG_TAIL_SHARE) ? $this->market->anyVariant() : $this->market->popularVariant($history);
            if (null !== $variantId) {
                $variants[$variantId] = self::weighted(self::QUANTITY_WEIGHTS);
            }
        }

        return [] === $variants ? throw new Skipped('No variant to buy.') : $variants;
    }

    private function cart(CartRef $cart, ?string $code): CartView
    {
        /** @var CartView */
        return $this->buses->query(new GetCart($cart, $code));
    }

    /**
     * The method of the earlier order when the cart offers it, else a method of the same kind (a courier only with an
     * address), else any.
     */
    private function option(CartView $view, ?string $methodId, bool $hasAddress): ?CartDeliveryOptionView
    {
        $options = $view->delivery->options ?? [];
        $usable = array_values(array_filter($options, static fn (CartDeliveryOptionView $option): bool => $hasAddress || 'pickup_point' === $option->kind));
        foreach ($usable as $option) {
            if ($option->methodId === $methodId) {
                return $option;
            }
        }

        return [] === $usable ? null : $usable[array_rand($usable)];
    }

    /**
     * The invoice details of the earlier order; an order to a pickup point needs them, so a buyer without any takes
     * the details of a private person from the order.
     *
     * @param array{full_name: string, street: ?string, postal_code: ?string, city: ?string, billing_details: ?string} $buyer
     *
     * @return array{type: string, name: string, nip: ?string, street: string, postalCode: string, city: string}|null
     */
    private static function billing(array $buyer, bool $toPoint): ?array
    {
        if (null !== $buyer['billing_details']) {
            /** @var array{type: string, name: string, nip: ?string, street: string, postalCode: string, city: string} $details */
            $details = json_decode($buyer['billing_details'], true, 512, \JSON_THROW_ON_ERROR);

            return ['type' => $details['type'], 'name' => $details['name'], 'nip' => $details['nip'], 'street' => $details['street'], 'postalCode' => $details['postalCode'], 'city' => $details['city']];
        }
        if (!$toPoint) {
            return null;
        }
        if (null === $buyer['street'] || null === $buyer['postal_code'] || null === $buyer['city']) {
            throw new Skipped('No address for the invoice of an order to a pickup point.');
        }

        return ['type' => 'person', 'name' => $buyer['full_name'], 'nip' => null, 'street' => $buyer['street'], 'postalCode' => $buyer['postal_code'], 'city' => $buyer['city']];
    }

    public static function chance(float $share): bool
    {
        return random_int(0, 999_999) < (int) ($share * 1_000_000);
    }

    /**
     * @param non-empty-list<int> $weights
     *
     * @return int 1 for the first weight, 2 for the second, ...
     */
    private static function weighted(array $weights): int
    {
        $roll = random_int(1, array_sum($weights));
        foreach ($weights as $index => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return $index + 1;
            }
        }

        return \count($weights);
    }
}
