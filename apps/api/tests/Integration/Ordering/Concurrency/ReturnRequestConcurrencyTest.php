<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Concurrency;

use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\AcceptReturnRequest;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Application\Command\RejectReturnRequest;
use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Application\Command\SubmitReturnRequest;
use App\Ordering\Application\OrderAccess;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\OrderModifiedConcurrently;
use App\Ordering\Domain\OrderTransitionNotAllowed;
use App\Ordering\Domain\ReturnRequestAlreadyDecided;
use App\Ordering\Domain\ReturnRequestModifiedConcurrently;
use App\Ordering\Domain\StaffTransition;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Inventory\CatalogFixture;
use App\Tests\Integration\Inventory\Concurrency\ConcurrentCommands;
use App\Tests\Integration\Inventory\Concurrency\Outcome;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\PickingPlans;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Requests of customers and decisions of staff at the same moment on PostgreSQL (docs/features/post-sale/spec.md,
 * R4), each participant a process of its own dispatching on command.bus. Every command locks the order first, so
 * requests, decisions and returns of one order run one after another: the pieces are never requested or returned
 * twice, and a request is decided once. The orders are placed, delivered and requested through the commands
 * beforehand and commit, so they are deleted after the test.
 */
final class ReturnRequestConcurrencyTest extends KernelTestCase
{
    private const int ROUNDS = 5;
    /** 1 000 net + 23 % VAT, the price of every variant of the test. */
    private const int GROSS = 1_230;

    private Connection $control;
    /** @var list<string> */
    private array $products = [];
    /** @var list<string> */
    private array $variants = [];
    /** @var list<string> */
    private array $carts = [];
    /** @var list<string> */
    private array $keys = [];

    protected function setUp(): void
    {
        // Boots the kernel, so its cache is warm before the participants boot theirs.
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
        $this->control->executeStatement("SET lock_timeout = '10s'");
    }

    protected function tearDown(): void
    {
        if ([] !== $this->keys) {
            $orderIds = $this->control->fetchFirstColumn('SELECT id FROM ordering_order WHERE idempotency_key IN (?)', [$this->keys], [ArrayParameterType::STRING]);
            OrderingFixture::deleteOrders($this->control, array_values(array_filter($orderIds, is_string(...))));
        }
        CartFixture::delete($this->control, $this->carts, []);
        if ([] !== $this->variants) {
            $this->control->executeStatement('DELETE FROM pricing_variant_price WHERE variant_id IN (?)', [$this->variants], [ArrayParameterType::STRING]);
        }
        StockFixture::delete($this->control, $this->variants, []);
        CatalogFixture::delete($this->control, $this->products);
        $this->control->close();
        parent::tearDown();
    }

    public function testRequestsOfTheSamePiecesWithOtherKeysEndWithOneRequest(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            [$orderId, $token, $variant] = $this->deliveredOrder(2);

            $outcomes = ConcurrentCommands::run($this->control, [
                self::submit($orderId, $token, Uuid::v4()->toRfc4122(), $variant, 2),
                self::submit($orderId, $token, Uuid::v4()->toRfc4122(), $variant, 2),
                self::submit($orderId, $token, Uuid::v4()->toRfc4122(), $variant, 1),
            ]);

            $message = 'round '.$round.': '.self::messages($outcomes);
            $requested = OrderingFixture::count($this->control, "SELECT COALESCE(SUM((line->>'quantity')::int), 0) FROM ordering_return_request, jsonb_array_elements(lines) line WHERE order_id = ?", [$orderId]);
            self::assertLessThanOrEqual(2, $requested, $message.': never more pieces requested than ordered');
            self::assertSame(\count($outcomes), self::ofKind($outcomes, Outcome::SUCCESS) + self::ofKind($outcomes, InvalidReturnQuantities::class), $message);
            self::assertSame(self::ofKind($outcomes, Outcome::SUCCESS), OrderingFixture::count($this->control, 'SELECT COUNT(*) FROM ordering_return_request WHERE order_id = ?', [$orderId]), $message);
            self::assertSame(range(1, self::ofKind($outcomes, Outcome::SUCCESS)), array_map(static fn (mixed $sequence): int => \is_int($sequence) ? $sequence : -1, $this->control->fetchFirstColumn('SELECT sequence FROM ordering_return_request WHERE order_id = ? ORDER BY sequence', [$orderId])), $message.': the numbers of the requests in a row');
        }
    }

    public function testARequestSentTwiceAtOnceWithOneKeyIsStoredOnce(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            [$orderId, $token, $variant] = $this->deliveredOrder(2);
            $key = Uuid::v4()->toRfc4122();

            $outcomes = ConcurrentCommands::run($this->control, [
                self::submit($orderId, $token, $key, $variant, 1),
                self::submit($orderId, $token, $key, $variant, 1),
            ]);

            $message = 'round '.$round.': '.self::messages($outcomes);
            self::assertSame([Outcome::SUCCESS => 2], self::kinds($outcomes), $message);
            self::assertSame([false, true], self::sorted(array_map(static fn (Outcome $outcome): mixed => $outcome->result['replayed'] ?? null, $outcomes)), $message.': one stored, one replayed');
            self::assertSame(1, OrderingFixture::count($this->control, 'SELECT COUNT(*) FROM ordering_return_request WHERE order_id = ?', [$orderId]), $message);
        }
    }

    public function testAnAcceptanceAndARejectionOfOneRequestEndWithOneDecision(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            [$orderId, $token, $variant] = $this->deliveredOrder(2);
            $requestId = $this->request($orderId, $token, $variant, 2);

            $outcomes = ConcurrentCommands::run($this->control, [
                new AcceptReturnRequest($requestId, 1, 'Przyjęte', null, 'kc-staff-1', 'anna'),
                new RejectReturnRequest($requestId, 1, 'Towar używany', 'kc-staff-2', 'ewa'),
                new AcceptReturnRequest($requestId, 1, 'Przyjęte', null, 'kc-staff-2', 'ewa'),
            ]);

            $message = 'round '.$round.': '.self::messages($outcomes);
            self::assertSame(1, self::ofKind($outcomes, Outcome::SUCCESS), $message);
            self::assertSame(2, self::ofKind($outcomes, ReturnRequestModifiedConcurrently::class) + self::ofKind($outcomes, ReturnRequestAlreadyDecided::class), $message);
            [$status, $version, $returnId] = $this->control->fetchNumeric('SELECT status, version, return_id FROM ordering_return_request WHERE id = ?', [$requestId]) ?: [];
            self::assertSame(2, $version, $message.': decided once');
            $returns = OrderingFixture::count($this->control, 'SELECT COUNT(*) FROM ordering_order_return WHERE order_id = ?', [$orderId]);
            if ('accepted' === $status) {
                self::assertSame(1, $returns, $message.': one return of the acceptance');
                self::assertSame($returnId, $this->control->fetchOne('SELECT id FROM ordering_order_return WHERE order_id = ?', [$orderId]), $message);
                self::assertSame('returned', $this->control->fetchOne('SELECT status FROM ordering_order WHERE id = ?', [$orderId]), $message);
            } else {
                self::assertSame('rejected', $status, $message);
                self::assertSame([0, null], [$returns, $returnId], $message.': nothing returned');
                self::assertSame('delivered', $this->control->fetchOne('SELECT status FROM ordering_order WHERE id = ?', [$orderId]), $message);
            }
        }
    }

    public function testAnAcceptanceAndAReturnFromThePanelOfTheSamePiecesReturnThemOnce(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            [$orderId, $token, $variant] = $this->deliveredOrder(2);
            $requestId = $this->request($orderId, $token, $variant, 2);

            $outcomes = ConcurrentCommands::run($this->control, [
                new AcceptReturnRequest($requestId, 1, 'Przyjęte', null, 'kc-staff-1', 'anna'),
                new ChangeOrderStatus($orderId, StaffTransition::Return, 4, 'Paczka wróciła', 'kc-staff-2', 'ewa', null, [], [new ReturnLine($variant, 2)]),
            ]);

            $message = 'round '.$round.': '.self::messages($outcomes);
            self::assertSame(1, self::ofKind($outcomes, Outcome::SUCCESS), $message);
            self::assertContains($outcomes[0]->kind, [Outcome::SUCCESS, InvalidReturnQuantities::class, OrderTransitionNotAllowed::class], $message);
            self::assertContains($outcomes[1]->kind, [Outcome::SUCCESS, OrderModifiedConcurrently::class], $message);
            self::assertSame(2, OrderingFixture::count($this->control, "SELECT COALESCE(SUM((line->>'quantity')::int), 0) FROM ordering_order_return, jsonb_array_elements(lines) line WHERE order_id = ?", [$orderId]), $message.': the two pieces returned once');
            self::assertSame(1, OrderingFixture::count($this->control, 'SELECT COUNT(*) FROM ordering_order_return WHERE order_id = ?', [$orderId]), $message);
            $expected = Outcome::SUCCESS === $outcomes[0]->kind ? ['accepted', 2] : ['submitted', 1];
            self::assertSame($expected, $this->control->fetchNumeric('SELECT status, version FROM ordering_return_request WHERE id = ?', [$requestId]), $message);
        }
    }

    private static function submit(string $orderId, string $token, string $key, string $variant, int $quantity): SubmitReturnRequest
    {
        return new SubmitReturnRequest($orderId, OrderAccess::guest($token), $key, 'withdrawal', null, null, [new ReturnLine($variant, $quantity)]);
    }

    /**
     * A request of the guest of a delivered order, stored before the test: its id, at version 1.
     */
    private function request(string $orderId, string $token, string $variant, int $quantity): string
    {
        $outcomes = ConcurrentCommands::run($this->control, [self::submit($orderId, $token, Uuid::v4()->toRfc4122(), $variant, $quantity)]);
        self::assertSame([Outcome::SUCCESS => 1], self::kinds($outcomes), self::messages($outcomes));
        $requestId = $this->control->fetchOne('SELECT id FROM ordering_return_request WHERE order_id = ?', [$orderId]);
        \assert(\is_string($requestId));

        return $requestId;
    }

    /**
     * An order of a guest of one line, placed through the command, paid as MarkOrderPaid pays it (written by SQL), then
     * shipped and delivered through the commands of staff: version 4.
     *
     * @return array{string, string, string} the order id, its access token and the variant of its line
     */
    private function deliveredOrder(int $quantity): array
    {
        [$variant, $product] = OrderingFixture::variant($this->control, 1_000, 10);
        $this->variants[] = $variant;
        $this->products[] = $product;
        $cart = CartFixture::cart($this->control, expiresAt: '+30 days', lines: [[$variant, $quantity]]);
        $this->carts[] = $cart;
        $key = 'return-request-concurrency-'.Uuid::v7()->toRfc4122();
        $this->keys[] = $key;
        $outcomes = ConcurrentCommands::run($this->control, [
            new PlaceOrder(CartReference::guest($cart), 'jan@example.com', 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa', OrderingFixture::freeDeliveryMethod($this->control), $quantity * self::GROSS, OrderingFixture::expectedOfCart($this->control, $cart), $key),
        ]);
        self::assertSame([Outcome::SUCCESS => 1], self::kinds($outcomes), self::messages($outcomes));
        [$orderId, $token] = $this->control->fetchNumeric('SELECT id, access_token FROM ordering_order WHERE idempotency_key = ?', [$key]) ?: [];
        \assert(\is_string($orderId) && \is_string($token));
        $this->control->executeStatement("UPDATE ordering_order SET status = 'paid', paid_at = now(), payment_id = gen_random_uuid(), version = version + 1 WHERE id = ? AND status = 'new'", [$orderId]);
        $this->control->executeStatement("INSERT INTO ordering_order_status_change (order_id, position, from_status, to_status, occurred_at, actor_type) VALUES (?, 1, 'new', 'paid', now(), 'system')", [$orderId]);
        foreach ([[StaffTransition::Ship, 2], [StaffTransition::Deliver, 3]] as [$transition, $version]) {
            $picking = StaffTransition::Ship === $transition ? PickingPlans::of(self::getContainer(), $orderId) : [];
            $outcomes = ConcurrentCommands::run($this->control, [new ChangeOrderStatus($orderId, $transition, $version, null, 'kc-staff-1', 'anna', null, $picking)]);
            self::assertSame([Outcome::SUCCESS => 1], self::kinds($outcomes), self::messages($outcomes));
        }

        return [$orderId, $token, $variant];
    }

    /**
     * @param list<Outcome> $outcomes
     */
    private static function ofKind(array $outcomes, string $kind): int
    {
        return \count(array_filter($outcomes, static fn (Outcome $outcome): bool => $kind === $outcome->kind));
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<mixed>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * @param list<Outcome> $outcomes
     *
     * @return array<string, int> the number of outcomes of each kind, by kind
     */
    private static function kinds(array $outcomes): array
    {
        $kinds = array_count_values(array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes));
        ksort($kinds);

        return $kinds;
    }

    /**
     * @param list<Outcome> $outcomes
     */
    private static function messages(array $outcomes): string
    {
        return implode('; ', array_map(static fn (Outcome $outcome): string => $outcome->kind.(null === $outcome->message ? '' : ' '.$outcome->message), $outcomes));
    }
}
