<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Application;

use App\Ordering\Application\OrderStatusLink;
use App\Ordering\Application\View\OrderTotalsView;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Application\View\ShippingAddressView;
use PHPUnit\Framework\TestCase;

/**
 * The link to the order in the e-mails: a guest gets the page of the order status with the access token after `#`
 * (a fragment never reaches a server, a log or a `Referer`), a customer the order in the history of the account.
 */
final class OrderStatusLinkTest extends TestCase
{
    private const string ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000aa';
    private const string TOKEN = 'dGhpcy1pcy1hLXRva2VuLW9mLXRoZS1ndWVzdC0xMjM';

    public function testAGuestGetsThePageOfTheOrderStatusWithTheTokenInTheFragment(): void
    {
        $link = new OrderStatusLink('https://worf.pl/');

        self::assertSame('https://worf.pl/zamowienie/'.self::ORDER.'#'.self::TOKEN, $link->of(self::view(self::TOKEN)));
        self::assertSame("\nStatus zamówienia, numer przesyłki i historia: https://worf.pl/zamowienie/".self::ORDER.'#'.self::TOKEN."\n", $link->paragraph(self::view(self::TOKEN)));
    }

    public function testACustomerGetsTheOrderInTheHistoryOfTheAccount(): void
    {
        $link = new OrderStatusLink('http://localhost:3000');

        self::assertSame('http://localhost:3000/konto/zamowienia/'.self::ORDER, $link->of(self::view(null)));
    }

    private static function view(?string $token): OrderView
    {
        return new OrderView(
            self::ORDER,
            'R-100001',
            'new',
            'jan@example.com',
            'Jan Kowalski',
            '+48600100200',
            new ShippingAddressView('Długa 1', '00-950', 'Warszawa', 'PL'),
            [],
            null,
            null,
            null,
            new OrderTotalsView(100, 0, 100, 'PLN'),
            new \DateTimeImmutable('2026-11-05 12:00:00+00:00'),
            new \DateTimeImmutable('2026-11-05 12:30:00+00:00'),
            $token,
        );
    }
}
