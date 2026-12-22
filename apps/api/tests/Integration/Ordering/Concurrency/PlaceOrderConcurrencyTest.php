<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Concurrency;

use App\Cart\Application\CartRef;
use App\Cart\Application\Command\AddCartItem;
use App\Cart\Application\Command\ChangeCartItemQuantity;
use App\Cart\Application\Command\MergeGuestCart;
use App\Cart\Application\Command\RemoveCartItem;
use App\Cart\Domain\CartLineNotFound;
use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Domain\CartContentChanged;
use App\Ordering\Domain\CartEmpty;
use App\Ordering\Domain\IdempotencyKeyReused;
use App\Ordering\Domain\InsufficientStockForOrder;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Inventory\CatalogFixture;
use App\Tests\Integration\Inventory\Concurrency\ConcurrentCommands;
use App\Tests\Integration\Inventory\Concurrency\Outcome;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\Monotonic;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * Scenarios O1 to O13 of the Checkout specification ("Testy – Współbieżność") on PostgreSQL: every participant is
 * a process of its own dispatching PlaceOrder (or MergeGuestCart) on command.bus (ConcurrentCommands of the Inventory
 * tests), all start at once. The scenarios whose result depends on which command takes the cart first (O5, O8–O10,
 * O12) fix that order (inOrder) and run each order. The others run 5 rounds on fresh variants, carts and keys. After every run the
 * reserved units of every variant of the test are the sum of its active reservations, and every order of the test
 * has a reservation with its id as the key and the same lines, the delivery method of the test with its cost
 * (docs/features/delivery/spec.md, W5) and the lines of the `expectedLines` of the request that placed it. The rows commit, so they are deleted after the test.
 */
final class PlaceOrderConcurrencyTest extends KernelTestCase
{
    private const int ROUNDS = 5;
    /** 1 000 net + 23 % VAT, the price of every variant of the test. */
    private const int GROSS = 1_230;
    /** The cost of the delivery method of every placement, below any threshold (it has none). */
    private const int DELIVERY = 1_999;

    private string $deliveryMethod;

    private Connection $control;
    /** @var list<string> */
    private array $products = [];
    /** @var list<string> */
    private array $variants = [];
    /** @var list<string> */
    private array $carts = [];
    /** @var list<string> */
    private array $customers = [];
    /** @var list<string> */
    private array $keys = [];
    /** @var array<string, array<string, int>> the expected lines of each placement by its key, sorted by variant */
    private array $expected = [];

    protected function setUp(): void
    {
        // Boots the kernel, so its cache is warm before the participants boot theirs.
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
        $this->control->executeStatement("SET lock_timeout = '10s'");
        $this->deliveryMethod = OrderingFixture::deliveryMethod($this->control, self::DELIVERY);
    }

    protected function tearDown(): void
    {
        if ([] !== $this->keys) {
            $orderIds = $this->control->fetchFirstColumn('SELECT id FROM ordering_order WHERE idempotency_key IN (?)', [$this->keys], [ArrayParameterType::STRING]);
            OrderingFixture::deleteOrders($this->control, array_values(array_filter($orderIds, is_string(...))));
        }
        CartFixture::delete($this->control, $this->carts, $this->customers);
        if ([] !== $this->variants) {
            $this->control->executeStatement('DELETE FROM pricing_variant_price WHERE variant_id IN (?)', [$this->variants], [ArrayParameterType::STRING]);
        }
        StockFixture::delete($this->control, $this->variants, []);
        CatalogFixture::delete($this->control, $this->products);
        OrderingFixture::deleteDeliveryMethods($this->control, [$this->deliveryMethod]);
        $this->control->close();
        parent::tearDown();
    }

    public function testO1TenGuestsBuyingTheLastThreeUnitsGetExactlyThreeOrders(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->variant(3);
            $carts = [];
            $commands = [];
            for ($i = 0; $i < 10; ++$i) {
                $carts[] = $cart = $this->guestCart([[$variant, 1]]);
                $commands[] = $this->place(CartReference::guest($cart), self::GROSS, [[$variant, 1]]);
            }

            $outcomes = ConcurrentCommands::run($this->control, $commands);

            $message = 'O1 round '.$round;
            self::assertSame([InsufficientStockForOrder::class => 7, Outcome::SUCCESS => 3], self::kinds($outcomes), $message.': '.self::messages($outcomes));
            self::assertSame([3, 3], OrderingFixture::stock($this->control, $variant), $message.': 3 reserved, none sold over the stock');
            foreach ($outcomes as $index => $outcome) {
                $expected = Outcome::SUCCESS === $outcome->kind ? [] : [[$variant, 1]];
                self::assertSame($expected, CartFixture::lines($this->control, $carts[$index]), $message.': a buyer has an empty cart, the others keep their line');
            }
            $this->assertInvariant($message);
        }
    }

    public function testO2TenPlacementsWithOneKeyFromOneCartGiveOneOrderAndNineReplays(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->variant(10);
            $cart = $this->guestCart([[$variant, 2]]);
            $command = $this->place(CartReference::guest($cart), 2 * self::GROSS, [[$variant, 2]]);

            $outcomes = ConcurrentCommands::run($this->control, array_fill(0, 10, $command));

            $message = 'O2 round '.$round;
            self::assertSame([Outcome::SUCCESS => 10], self::kinds($outcomes), $message.': '.self::messages($outcomes));
            self::assertSame([false => 1, true => 9], self::replays($outcomes), $message.': one placement, nine replays');
            self::assertCount(1, array_unique(self::orderIds($outcomes)), $message.': the same order every time');
            self::assertSame(1, $this->orderCount($command->idempotencyKey), $message);
            self::assertSame([10, 2], OrderingFixture::stock($this->control, $variant), $message.': reserved once');
            $this->assertInvariant($message);
        }
    }

    public function testO3TwoPlacementsWithDifferentKeysFromOneCartGiveOneOrder(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->variant(10);
            $cart = $this->guestCart([[$variant, 1]]);

            $outcomes = ConcurrentCommands::run($this->control, [
                $this->place(CartReference::guest($cart), self::GROSS, [[$variant, 1]]),
                $this->place(CartReference::guest($cart), self::GROSS, [[$variant, 1]]),
            ]);

            $message = 'O3 round '.$round;
            self::assertSame([CartEmpty::class => 1, Outcome::SUCCESS => 1], self::kinds($outcomes), $message.': '.self::messages($outcomes));
            self::assertSame([10, 1], OrderingFixture::stock($this->control, $variant), $message);
            $this->assertInvariant($message);
        }
    }

    public function testO4TwoCartsWithTwoLastUnitsInOppositeOrderGiveOneOrderWithoutADeadlock(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $a = $this->variant(1);
            $b = $this->variant(1);
            $first = $this->guestCart([[$a, 1], [$b, 1]]);
            $second = $this->guestCart([[$b, 1], [$a, 1]]);

            $outcomes = ConcurrentCommands::run($this->control, [
                $this->place(CartReference::guest($first), 2 * self::GROSS, [[$a, 1], [$b, 1]]),
                $this->place(CartReference::guest($second), 2 * self::GROSS, [[$b, 1], [$a, 1]]),
            ]);

            $message = 'O4 round '.$round;
            self::assertSame([InsufficientStockForOrder::class => 1, Outcome::SUCCESS => 1], self::kinds($outcomes), $message.': '.self::messages($outcomes));
            self::assertSame([1, 1], OrderingFixture::stock($this->control, $a), $message);
            self::assertSame([1, 1], OrderingFixture::stock($this->control, $b), $message);
            $this->assertInvariant($message);
        }
    }

    /**
     * O13: ten carts of the same five variants, each in another order of its lines, placed at once, with the stocks
     * of three orders (the stocks are written for all lines together): exactly three orders, every variant reserved
     * three times and never over its stock, no deadlock and no lost write of a version.
     */
    public function testO13TenCartsOfTheSameFiveVariantsInAnyOrderGetExactlyThreeOrders(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variants = [];
            for ($i = 0; $i < 5; ++$i) {
                $variants[] = $this->variant(6);
            }
            $commands = [];
            for ($i = 0; $i < 10; ++$i) {
                $lines = array_map(static fn (string $variant): array => [$variant, 2], $variants);
                shuffle($lines);
                $commands[] = $this->place(CartReference::guest($this->guestCart($lines)), 10 * self::GROSS, $lines);
            }

            $outcomes = ConcurrentCommands::run($this->control, $commands);

            $message = 'O13 round '.$round;
            self::assertSame([InsufficientStockForOrder::class => 7, Outcome::SUCCESS => 3], self::kinds($outcomes), $message.': '.self::messages($outcomes));
            foreach ($variants as $variant) {
                self::assertSame([6, 6], OrderingFixture::stock($this->control, $variant), $message.': 3 orders of 2 units reserved, none over the stock');
                self::assertSame(4, $this->control->fetchOne('SELECT version FROM inventory_stock_item WHERE variant_id = ?', [$variant]), $message.': one version step per order');
            }
            $this->assertInvariant($message);
        }
    }

    /**
     * O5: a placement of a customer and a merge of a guest cart into that customer, both on their way, in both orders
     * of the lock of the customer cart (inOrder) and with the list of the checkout from before and after the merge.
     * No line is lost and an order always has the lines of its list: a placement first orders its list when the cart
     * still is that list (before) or is refused (after); a merge first leaves the cart of both lists, so the placement
     * orders the list from after the merge or is refused.
     */
    public function testO5APlacementOfACustomerAtOnceWithAMergeIntoThatCustomerLosesNoLine(): void
    {
        foreach ([[true, true], [true, false], [false, true], [false, false]] as [$listBefore, $placementFirst]) {
            $customer = $this->customer();
            $own = $this->variant(10);
            $guestVariant = $this->variant(10);
            $cart = CartFixture::cart($this->control, customerId: $customer, expiresAt: '+180 days', lines: [[$own, 1]]);
            $this->carts[] = $cart;
            $guest = $this->guestCart([[$guestVariant, 2]]);
            $placement = $listBefore
                ? $this->place(CartReference::customer($customer), self::GROSS, [[$own, 1]])
                : $this->place(CartReference::customer($customer), 3 * self::GROSS, [[$own, 1], [$guestVariant, 2]]);
            $merge = new MergeGuestCart($customer, $guest);

            $outcomes = $this->inOrder($cart, $placementFirst ? [$placement, $merge] : [$merge, $placement]);

            $message = 'O5 '.($listBefore ? 'list before the merge' : 'list after the merge').', '.($placementFirst ? 'placement first' : 'merge first');
            [$placed, $merged] = $placementFirst ? $outcomes : [$outcomes[1], $outcomes[0]];
            self::assertSame(Outcome::SUCCESS, $merged->kind, $message.': '.$merged->message);
            self::assertSame('merged', $merged->result['result'] ?? null, $message);
            self::assertSame($listBefore === $placementFirst ? Outcome::SUCCESS : CartContentChanged::class, $placed->kind, $message.': '.$placed->message);
            $ordered = [];
            if (Outcome::SUCCESS === $placed->kind) {
                $orderId = self::orderIdOf($placed);
                self::assertNotNull($orderId);
                $ordered = OrderingFixture::orderLines($this->control, $orderId);
            }
            $inCart = [];
            foreach (CartFixture::lines($this->control, $this->customerCart($customer)) as [$variant, $quantity]) {
                $inCart[$variant] = $quantity;
            }
            self::assertSame(1, ($ordered[$own] ?? 0) + ($inCart[$own] ?? 0), $message.': the own line is in the order or in the cart');
            self::assertSame(2, ($ordered[$guestVariant] ?? 0) + ($inCart[$guestVariant] ?? 0), $message.': the guest line is in the order or in the cart');
            self::assertSame([], array_intersect_key($ordered, $inCart), $message.': a line is in one place only');
            if (CartContentChanged::class === $placed->kind) {
                self::assertSame(self::sorted([$own => 1, $guestVariant => 2]), self::sorted($inCart), $message.': all the lines are in the cart');
            }
            $this->assertInvariant($message);
        }
    }

    public function testO6TenReplaysAfterTheGuestCartWasMergedOrExpiredGiveTheSameOrder(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->variant(10);
            $cart = $this->guestCart([[$variant, 1]]);
            $command = $this->place(CartReference::guest($cart), self::GROSS, [[$variant, 1]]);
            [$first] = ConcurrentCommands::run($this->control, [$command]);
            self::assertSame(Outcome::SUCCESS, $first->kind, (string) $first->message);
            $orderId = self::orderIdOf($first);
            if (1 === $round % 2) {
                [$merge] = ConcurrentCommands::run($this->control, [new MergeGuestCart($this->customer(), $cart)]);
                self::assertSame('merged', $merge->result['result'] ?? null, (string) $merge->message);
            } else {
                $this->control->executeStatement("UPDATE cart_cart SET expires_at = now() - interval '1 day' WHERE id = ?", [$cart]);
            }

            $outcomes = ConcurrentCommands::run($this->control, array_fill(0, 10, $command));

            $message = 'O6 round '.$round.(1 === $round % 2 ? ' (merged)' : ' (expired)');
            self::assertSame([Outcome::SUCCESS => 10], self::kinds($outcomes), $message.': no 404; '.self::messages($outcomes));
            self::assertSame([true => 10], self::replays($outcomes), $message);
            self::assertSame([$orderId], array_values(array_unique(self::orderIds($outcomes))), $message.': the same order');
            self::assertSame([10, 1], OrderingFixture::stock($this->control, $variant), $message.': no new reservation');
            $this->assertInvariant($message);
        }
    }

    /**
     * Odd rounds: two guest carts; even rounds: two customers. Both send the same key and the same data.
     */
    public function testO7OneKeyFromTwoCartsAtOnceGivesOneOrderAndOneIdempotencyKeyReusedWithoutItsData(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->variant(10);
            if (1 === $round % 2) {
                $refs = [CartReference::guest($this->guestCart([[$variant, 1]])), CartReference::guest($this->guestCart([[$variant, 1]]))];
            } else {
                $refs = [];
                for ($i = 0; $i < 2; ++$i) {
                    $customer = $this->customer();
                    $this->carts[] = CartFixture::cart($this->control, customerId: $customer, expiresAt: '+180 days', lines: [[$variant, 1]]);
                    $refs[] = CartReference::customer($customer);
                }
            }
            $key = $this->key();

            $outcomes = ConcurrentCommands::run($this->control, array_map(fn (CartReference $ref): PlaceOrder => $this->place($ref, self::GROSS, [[$variant, 1]], $key), $refs));

            $message = 'O7 round '.$round.(1 === $round % 2 ? ' (guests)' : ' (customers)');
            self::assertSame([IdempotencyKeyReused::class => 1, Outcome::SUCCESS => 1], self::kinds($outcomes), $message.': '.self::messages($outcomes));
            $winner = Outcome::SUCCESS === $outcomes[0]->kind ? 0 : 1;
            $loser = 1 - $winner;
            self::assertSame('Ten klucz żądania był już użyty dla innego zamówienia.', $outcomes[$loser]->message, $message);
            self::assertNull($outcomes[$loser]->result, $message.': the refusal carries no order');
            $order = $outcomes[$winner]->result['order'] ?? null;
            self::assertIsArray($order);
            foreach (['orderId', 'number', 'email'] as $field) {
                self::assertIsString($order[$field]);
                self::assertStringNotContainsString($order[$field], (string) $outcomes[$loser]->message, $message);
            }
            self::assertSame(1, $this->orderCount($key), $message);
            self::assertSame([10, 1], OrderingFixture::stock($this->control, $variant), $message.': one reservation');
            self::assertSame([[$variant, 1]], CartFixture::lines($this->control, $this->cartIdOf($refs[$loser])), $message.': the cart of the loser keeps its line');
            self::assertSame([], CartFixture::lines($this->control, $this->cartIdOf($refs[$winner])), $message);
            $this->assertInvariant($message);
        }
    }

    /**
     * O8: the list of the checkout is from before a change of the quantity of its line in another tab, both on their
     * way, in both orders of the lock of the cart (inOrder). A placement first orders the quantity of the list and the
     * late change finds no line; a change first leaves the new quantity in the cart and the placement is refused.
     * Never an order with the new quantity.
     */
    public function testO8APlacementWithTheListFromBeforeAChangeOfTheQuantityNeverOrdersTheNewQuantity(): void
    {
        foreach ([true, false] as $placementFirst) {
            $variant = $this->variant(10);
            $cart = $this->guestCart([[$variant, 1]]);
            $placement = $this->place(CartReference::guest($cart), self::GROSS, [[$variant, 1]]);
            $change = new ChangeCartItemQuantity(CartRef::guest($cart), $variant, 3);

            $outcomes = $this->inOrder($cart, $placementFirst ? [$placement, $change] : [$change, $placement]);

            $message = 'O8 '.($placementFirst ? 'placement first' : 'change first');
            [$placed, $changed] = $placementFirst ? $outcomes : [$outcomes[1], $outcomes[0]];
            if ($placementFirst) {
                self::assertSame(Outcome::SUCCESS, $placed->kind, $message.': '.$placed->message);
                self::assertSame(CartLineNotFound::class, $changed->kind, $message.': the late change finds the emptied cart: '.$changed->message);
                self::assertSame([$variant => 1], OrderingFixture::orderLines($this->control, (string) self::orderIdOf($placed)), $message);
                self::assertSame([], CartFixture::lines($this->control, $cart), $message);
            } else {
                self::assertSame(CartContentChanged::class, $placed->kind, $message.': '.$placed->message);
                self::assertSame(Outcome::SUCCESS, $changed->kind, $message.': '.$changed->message);
                self::assertSame([[$variant, 3]], CartFixture::lines($this->control, $cart), $message.': the new quantity stays in the cart');
            }
            $this->assertInvariant($message);
        }
    }

    /**
     * O9: another variant is added in another tab while the checkout places the order, in both orders of the lock of
     * the cart (inOrder). A placement first orders the lines of the list and leaves the cart only the new line; an
     * addition first makes the placement refused with both lines in the cart. The added line is never ordered and
     * never lost.
     */
    public function testO9APlacementAtOnceWithAnAdditionOfAnotherVariantNeverOrdersTheAddedLine(): void
    {
        foreach ([true, false] as $placementFirst) {
            $variant = $this->variant(10);
            $added = $this->variant(10);
            $cart = $this->guestCart([[$variant, 1]]);
            $placement = $this->place(CartReference::guest($cart), self::GROSS, [[$variant, 1]]);
            $addition = new AddCartItem(CartRef::guest($cart), $added, 2);

            $outcomes = $this->inOrder($cart, $placementFirst ? [$placement, $addition] : [$addition, $placement]);

            $message = 'O9 '.($placementFirst ? 'placement first' : 'addition first');
            [$placed, $addedOutcome] = $placementFirst ? $outcomes : [$outcomes[1], $outcomes[0]];
            self::assertSame(Outcome::SUCCESS, $addedOutcome->kind, $message.': '.$addedOutcome->message);
            if ($placementFirst) {
                self::assertSame(Outcome::SUCCESS, $placed->kind, $message.': '.$placed->message);
                self::assertSame([$variant => 1], OrderingFixture::orderLines($this->control, (string) self::orderIdOf($placed)), $message);
                self::assertSame([[$added, 2]], CartFixture::lines($this->control, $cart), $message.': the cart has only the new line');
            } else {
                self::assertSame(CartContentChanged::class, $placed->kind, $message.': '.$placed->message);
                self::assertSame([[$variant, 1], [$added, 2]], CartFixture::lines($this->control, $cart), $message.': the cart has both lines');
            }
            $this->assertInvariant($message);
        }
    }

    /**
     * O10: one of two lines is removed in another tab while the checkout places the order of both, in both orders of
     * the lock of the cart (inOrder). A placement first orders both lines and the late removal changes nothing
     * (RemoveCartItem takes a missing line as done); a removal first makes the placement refused with the other line
     * in the cart.
     */
    public function testO10APlacementOfTwoLinesAtOnceWithARemovalOfOneOrdersBothOrNone(): void
    {
        foreach ([true, false] as $placementFirst) {
            $a = $this->variant(10);
            $b = $this->variant(10);
            $cart = $this->guestCart([[$a, 1], [$b, 1]]);
            $placement = $this->place(CartReference::guest($cart), 2 * self::GROSS, [[$a, 1], [$b, 1]]);
            $removal = new RemoveCartItem(CartRef::guest($cart), $b);

            $outcomes = $this->inOrder($cart, $placementFirst ? [$placement, $removal] : [$removal, $placement]);

            $message = 'O10 '.($placementFirst ? 'placement first' : 'removal first');
            [$placed, $removed] = $placementFirst ? $outcomes : [$outcomes[1], $outcomes[0]];
            self::assertSame(Outcome::SUCCESS, $removed->kind, $message.': '.$removed->message);
            if ($placementFirst) {
                self::assertSame(Outcome::SUCCESS, $placed->kind, $message.': '.$placed->message);
                self::assertSame(self::sorted([$a => 1, $b => 1]), OrderingFixture::orderLines($this->control, (string) self::orderIdOf($placed)), $message);
                self::assertSame([], CartFixture::lines($this->control, $cart), $message);
            } else {
                self::assertSame(CartContentChanged::class, $placed->kind, $message.': '.$placed->message);
                self::assertSame([[$a, 1]], CartFixture::lines($this->control, $cart), $message.': the cart has the other line');
            }
            $this->assertInvariant($message);
        }
    }

    /**
     * O11: two placements with different keys from one cart, one with the current list and one with a stale one.
     * Exactly one order, with the current list; the stale one is refused as changed (before) or empty (after).
     */
    public function testO11TwoPlacementsFromOneCartWithACurrentAndAStaleListGiveOneOrderOfTheCurrentList(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->variant(10);
            $cart = $this->guestCart([[$variant, 2]]);
            $current = $this->place(CartReference::guest($cart), 2 * self::GROSS, [[$variant, 2]]);
            $stale = $this->place(CartReference::guest($cart), self::GROSS, [[$variant, 1]]);
            $odd = 1 === $round % 2;

            $outcomes = ConcurrentCommands::run($this->control, $odd ? [$current, $stale] : [$stale, $current]);

            $message = 'O11 round '.$round;
            [$currentOutcome, $staleOutcome] = $odd ? $outcomes : [$outcomes[1], $outcomes[0]];
            self::assertSame(Outcome::SUCCESS, $currentOutcome->kind, $message.': '.$currentOutcome->message);
            self::assertContains($staleOutcome->kind, [CartContentChanged::class, CartEmpty::class], $message.': '.$staleOutcome->message);
            self::assertSame(1, $this->orderCount($current->idempotencyKey), $message);
            self::assertSame(0, $this->orderCount($stale->idempotencyKey), $message);
            self::assertSame([$variant => 2], OrderingFixture::orderLines($this->control, (string) self::orderIdOf($currentOutcome)), $message);
            self::assertSame([10, 2], OrderingFixture::stock($this->control, $variant), $message.': one reservation');
            $this->assertInvariant($message);
        }
    }

    /**
     * O12: the gap the expected lines close (R1 of docs/features/cart-order-consistency/spec.md). Two variants of the same
     * price; the checkout showed A × 2 and B × 1, and another tab turns the cart into A × 1 and B × 2, the same total.
     * The change takes two commands (B to 2, A to 1) and the state between them has another total, which the total
     * check alone would catch; so one setup changes B before the run (the cart is A × 2, B × 2 when it starts) and only
     * the change of A runs with the placement: the placement sees the state between (first) or the final state with the
     * same total (after the change). The other runs both changes with the placement from A × 2, B × 1. Each runs in both
     * orders of the lock of the cart (inOrder). Only a placement first from the cart of its list orders, exactly the
     * lines of the list, and the changes then find the emptied cart; every other placement is refused as changed and
     * the changes are in the cart. Never an order of A × 1 and B × 2.
     */
    public function testO12SwappedQuantitiesAtTheSameTotalInAnotherTabNeverGiveAnOrderOfOtherLines(): void
    {
        foreach ([[true, true], [true, false], [false, true], [false, false]] as [$bChangedBefore, $placementFirst]) {
            $a = $this->variant(10);
            $b = $this->variant(10);
            $cart = $this->guestCart($bChangedBefore ? [[$a, 2], [$b, 2]] : [[$a, 2], [$b, 1]]);
            $changes = $bChangedBefore
                ? [new ChangeCartItemQuantity(CartRef::guest($cart), $a, 1)]
                : [new ChangeCartItemQuantity(CartRef::guest($cart), $b, 2), new ChangeCartItemQuantity(CartRef::guest($cart), $a, 1)];
            $placement = $this->place(CartReference::guest($cart), 3 * self::GROSS, [[$a, 2], [$b, 1]]);

            $outcomes = $this->inOrder($cart, $placementFirst ? [$placement, ...$changes] : [...$changes, $placement]);

            $message = 'O12 '.($bChangedBefore ? 'B changed before, A at once' : 'A and B at once').', '.($placementFirst ? 'placement first' : 'changes first');
            $placed = $placementFirst ? $outcomes[0] : $outcomes[\count($outcomes) - 1];
            $changed = $placementFirst ? \array_slice($outcomes, 1) : \array_slice($outcomes, 0, -1);
            if ($placementFirst && !$bChangedBefore) {
                self::assertSame(Outcome::SUCCESS, $placed->kind, $message.': '.$placed->message);
                self::assertSame(self::sorted([$a => 2, $b => 1]), OrderingFixture::orderLines($this->control, (string) self::orderIdOf($placed)), $message.': the order has the lines of the list');
                foreach ($changed as $change) {
                    self::assertSame(CartLineNotFound::class, $change->kind, $message.': a change after the order finds the emptied cart: '.$change->message);
                }
                self::assertSame([], CartFixture::lines($this->control, $cart), $message);
            } else {
                self::assertSame(CartContentChanged::class, $placed->kind, $message.': '.$placed->message);
                foreach ($changed as $change) {
                    self::assertSame(Outcome::SUCCESS, $change->kind, $message.': '.$change->message);
                }
                self::assertSame([[$a, 1], [$b, 2]], CartFixture::lines($this->control, $cart), $message.': the changes are in the cart');
            }
            $this->assertInvariant($message);
        }
    }

    /**
     * Runs the commands while all of them are on their way, in a fixed order of the lock of the cart (#899): a
     * participant locks the row of the cart; the first command starts and waits for it, each next one starts only once
     * the one before it waits too, and the holder commits when all of them wait. PostgreSQL grants a row to its waiters
     * in the order they came, so the commands take the cart in the order given and both branches of a scenario are
     * tested on purpose, not by chance. The waiting is read from pg_locks, never timed.
     *
     * @param list<object> $commands
     *
     * @return list<Outcome> in the order of the commands
     */
    private function inOrder(string $cartId, array $commands): array
    {
        $tag = 'place-order-'.bin2hex(random_bytes(8));
        $held = sys_get_temp_dir().'/'.$tag;
        $count = \count($commands);
        $participants = [static function (ContainerInterface $container) use ($cartId, $count, $held, $tag): array {
            $connection = $container->get('doctrine.dbal.default_connection');
            \assert($connection instanceof Connection);
            $connection->beginTransaction();
            $connection->executeQuery('SELECT id FROM cart_cart WHERE id = ? FOR UPDATE', [$cartId]);
            touch($held);
            $allWaited = self::await(static fn (): bool => self::waiting($connection, $tag) === $count);
            $connection->commit();

            return ['allWaited' => $allWaited];
        }];
        foreach ($commands as $index => $command) {
            $participants[] = static function (ContainerInterface $container) use ($command, $index, $held, $tag): mixed {
                $connection = $container->get('doctrine.dbal.default_connection');
                $bus = $container->get('command.bus');
                \assert($connection instanceof Connection && $bus instanceof MessageBusInterface);
                // The tag names the backends of this run, so a lock waited on elsewhere in the database does not count.
                $connection->executeStatement(\sprintf("SET application_name = '%s'", $tag));
                if (!self::await(static fn (): bool => is_file($held) && self::waiting($connection, $tag) === $index)) {
                    throw new \RuntimeException(\sprintf('Command %d did not find the %d commands before it waiting.', $index, $index));
                }

                return $bus->dispatch($command)->last(HandledStamp::class)?->getResult();
            };
        }

        try {
            $outcomes = ConcurrentCommands::run($this->control, $participants);
        } finally {
            if (is_file($held)) {
                unlink($held);
            }
        }
        $holder = array_shift($outcomes);
        self::assertNotNull($holder);
        self::assertSame(Outcome::SUCCESS, $holder->kind, (string) $holder->message);
        self::assertSame(['allWaited' => true], $holder->result, 'the cart was held until every command waited for it');

        return $outcomes;
    }

    /** The backends of this run (`$tag`) other than this one that wait for a lock of a row or a transaction (not an advisory one). */
    private static function waiting(Connection $connection, string $tag): int
    {
        return OrderingFixture::count($connection, "SELECT COUNT(DISTINCT l.pid) FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid WHERE NOT l.granted AND l.locktype <> 'advisory' AND a.application_name = ? AND l.pid <> pg_backend_pid()", [$tag]);
    }

    /**
     * @param \Closure(): bool $condition
     */
    private static function await(\Closure $condition): bool
    {
        $deadline = Monotonic::seconds() + 10.0;
        while (!$condition()) {
            if (Monotonic::seconds() > $deadline) {
                return false;
            }
            usleep(5000);
        }

        return true;
    }

    /**
     * The reserved units of every variant of the test are the sum of its active reservations, every order of the
     * test has a reservation with its id as the key and the same lines as the order, and the lines of every order are
     * the `expectedLines` of the request that placed it.
     */
    private function assertInvariant(string $message): void
    {
        foreach ($this->variants as $variant) {
            [, $reserved] = OrderingFixture::stock($this->control, $variant);
            $active = $this->control->fetchOne("SELECT COALESCE(SUM(l.quantity), 0) FROM inventory_reservation_line l JOIN inventory_reservation r ON r.reservation_key = l.reservation_key WHERE r.status = 'active' AND l.variant_id = ?", [$variant]);
            self::assertSame($reserved, $active, $message.': reserved = active reservations of '.$variant);
        }
        if ([] === $this->keys) {
            return;
        }
        foreach ($this->control->fetchFirstColumn('SELECT id FROM ordering_order WHERE idempotency_key IN (?)', [$this->keys], [ArrayParameterType::STRING]) as $orderId) {
            \assert(\is_string($orderId));
            self::assertSame('active', $this->control->fetchOne('SELECT status FROM inventory_reservation WHERE reservation_key = ?', [$orderId]), $message.': order '.$orderId.' has its reservation');
            self::assertSame(OrderingFixture::orderLines($this->control, $orderId), OrderingFixture::reservation($this->control, $orderId), $message.': with the lines of the order');
            self::assertSame([$this->deliveryMethod, self::DELIVERY], $this->control->fetchNumeric('SELECT delivery_method_id, delivery_gross FROM ordering_order WHERE id = ?', [$orderId]), $message.': order '.$orderId.' has the method and its cost');
            self::assertSame(self::DELIVERY, $this->control->fetchOne('SELECT SUM(gross)::int FROM ordering_order_delivery_vat WHERE order_id = ?', [$orderId]), $message.': split over the VAT rates');
            $key = $this->control->fetchOne('SELECT idempotency_key FROM ordering_order WHERE id = ?', [$orderId]);
            \assert(\is_string($key));
            self::assertSame($this->expected[$key], OrderingFixture::orderLines($this->control, $orderId), $message.': order '.$orderId.' has the lines of its list');
        }
    }

    /**
     * @param int                      $expectedTotalGross of the goods; the cost of the delivery is added
     * @param list<array{string, int}> $expectedLines      the lines the checkout showed: variant id and quantity
     */
    private function place(CartReference $cart, int $expectedTotalGross, array $expectedLines, ?string $key = null): PlaceOrder
    {
        $key ??= $this->key();
        $quantities = [];
        foreach ($expectedLines as [$variant, $quantity]) {
            $quantities[$variant] = $quantity;
        }
        $this->expected[$key] = self::sorted($quantities);

        return new PlaceOrder($cart, 'jan@example.com', 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa', $this->deliveryMethod, $expectedTotalGross + self::DELIVERY, OrderingFixture::expected($expectedLines), $key);
    }

    /**
     * @param array<string, int> $lines
     *
     * @return array<string, int>
     */
    private static function sorted(array $lines): array
    {
        ksort($lines);

        return $lines;
    }

    private function key(): string
    {
        $key = 'concurrency-'.Uuid::v7()->toRfc4122();
        $this->keys[] = $key;

        return $key;
    }

    private function variant(int $stock): string
    {
        [$variant, $product] = OrderingFixture::variant($this->control, 1_000, $stock);
        $this->variants[] = $variant;
        $this->products[] = $product;

        return $variant;
    }

    /**
     * @param list<array{string, int}> $lines
     */
    private function guestCart(array $lines): string
    {
        $cart = CartFixture::cart($this->control, expiresAt: '+30 days', lines: $lines);
        $this->carts[] = $cart;

        return $cart;
    }

    private function customer(): string
    {
        $customer = 'ordering-concurrency-'.Uuid::v7()->toRfc4122();
        $this->customers[] = $customer;

        return $customer;
    }

    private function customerCart(string $customer): string
    {
        $id = $this->control->fetchOne('SELECT id FROM cart_cart WHERE customer_id = ?', [$customer]);
        \assert(\is_string($id));

        return $id;
    }

    private function cartIdOf(CartReference $ref): string
    {
        return null !== $ref->customerId ? $this->customerCart($ref->customerId) : (string) $ref->cartId;
    }

    private function orderCount(string $key): int
    {
        return OrderingFixture::count($this->control, 'SELECT COUNT(*) FROM ordering_order WHERE idempotency_key = ?', [$key]);
    }

    /**
     * @param list<Outcome> $outcomes successes of PlaceOrder
     *
     * @return array<int, int> count by replayed (0: placed, 1: replayed)
     */
    private static function replays(array $outcomes): array
    {
        $replays = array_count_values(array_map(static fn (Outcome $o): int => match ($o->result['replayed'] ?? null) {
            true => 1,
            false => 0,
            default => -1,
        }, $outcomes));
        ksort($replays);

        return $replays;
    }

    /**
     * @param list<Outcome> $outcomes
     *
     * @return list<string>
     */
    private static function orderIds(array $outcomes): array
    {
        return array_map(static fn (Outcome $o): string => self::orderIdOf($o) ?? '', $outcomes);
    }

    private static function orderIdOf(Outcome $outcome): ?string
    {
        $order = $outcome->result['order'] ?? null;
        $orderId = \is_array($order) ? ($order['orderId'] ?? null) : null;

        return \is_string($orderId) ? $orderId : null;
    }

    /**
     * @param list<Outcome> $outcomes
     *
     * @return array<string, int> outcome kind => count, by kind
     */
    private static function kinds(array $outcomes): array
    {
        $kinds = array_count_values(array_map(static fn (Outcome $o): string => $o->kind, $outcomes));
        ksort($kinds);

        return $kinds;
    }

    /**
     * @param list<Outcome> $outcomes
     */
    private static function messages(array $outcomes): string
    {
        return implode('; ', array_filter(array_map(static fn (Outcome $o): ?string => $o->message, $outcomes)));
    }
}
