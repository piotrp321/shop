<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cart;

use App\Cart\Application\CartRef;
use App\Cart\Application\Query\GetCart;
use App\Cart\Application\View\CartLineView;
use App\Cart\Application\View\CartView;
use App\Cart\Application\View\RejectedCartDiscount;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use App\Tests\Support\StatementCounter;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The read of a cart asks Pricing once (docs/features/cart/spec.md, the quote of the read): the prices of every line
 * come from the one read of QuoteBasket, so its statements do not grow with the lines or their states.
 */
final class GetCartStatementsTest extends MessagingKernelTestCase
{
    use HandleTrait;

    private Connection $db;
    private StatementCounter $counter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->connection();
        OrderingFixture::freeDeliveryMethod($this->db);
        $counter = self::getContainer()->get(StatementCounter::class);
        \assert($counter instanceof StatementCounter);
        $this->counter = $counter;
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->messageBus = $bus;
    }

    public function testTheReadOfTenLinesInEveryStateTakesAsManyStatementsAsOfOneAndReadsThePricesOnce(): void
    {
        $this->read($this->cart(1)[0], null);

        $one = $this->cart(1);
        [, $seven] = $this->cart(7);
        [$outOfStock] = OrderingFixture::variant($this->db, 2_000, 0);
        [$noPrice] = OrderingFixture::variant($this->db, 3_000, 10);
        $this->db->executeStatement('DELETE FROM pricing_variant_price WHERE variant_id = ?', [$noPrice]);
        [$insufficient] = OrderingFixture::variant($this->db, 4_000, 1);
        $ten = CartFixture::cart($this->db, expiresAt: '+3 days', lines: [...$seven, [$outOfStock, 1], [$noPrice, 1], [$insufficient, 2]]);

        $measured = [];
        foreach (['one' => $one[0], 'ten' => $ten] as $name => $cart) {
            foreach ([null, 'NIEZNANY'] as $code) {
                $statements = $this->counter->count();
                $this->counter->record();
                $view = $this->read($cart, $code);
                $sql = $this->counter->recorded();
                $measured[$name][] = $this->counter->count() - $statements;

                self::assertCount(1, array_filter($sql, static fn (string $statement): bool => str_contains($statement, 'FROM pricing_variant_price')), 'one read of the prices');
                if ('ten' === $name) {
                    self::assertSame(
                        [...array_fill(0, 7, ['purchasable', 1_230]), ['out_of_stock', 2_460], ['no_price', null], ['insufficient_stock', 4_920]],
                        array_map(static fn (CartLineView $line): array => [$line->state, $line->unitPrice?->gross], $view->lines),
                    );
                    self::assertSame(7 * 1_230, $view->totals->gross);
                    if (null === $code) {
                        self::assertNull($view->discount);
                    } else {
                        self::assertInstanceOf(RejectedCartDiscount::class, $view->discount);
                        self::assertSame('invalid', $view->discount->reason);
                    }
                }
            }
        }

        self::assertSame($measured['one'], $measured['ten']);
    }

    /**
     * @return array{string, list<array{string, int}>} the cart and its lines
     */
    private function cart(int $lines): array
    {
        $cartLines = [];
        for ($i = 0; $i < $lines; ++$i) {
            [$variant] = OrderingFixture::variant($this->db, 1_000, 100);
            $cartLines[] = [$variant, 1];
        }

        return [CartFixture::cart($this->db, expiresAt: '+3 days', lines: $cartLines), $cartLines];
    }

    private function read(string $cart, ?string $code): CartView
    {
        $view = $this->handle(new GetCart(CartRef::guest($cart), $code));
        \assert($view instanceof CartView);

        return $view;
    }
}
