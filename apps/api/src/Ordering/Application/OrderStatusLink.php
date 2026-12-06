<?php

declare(strict_types=1);

namespace App\Ordering\Application;

use App\Ordering\Application\View\OrderView;

/**
 * The link of the e-mails of an order to its status in the store (docs/features/checkout/spec.md, P11): a guest order
 * leads to the page of the order status with the access token after `#`, so the token never reaches a server, a log
 * or a `Referer`; an order of a customer to the order in the history of the account.
 */
final readonly class OrderStatusLink
{
    private string $storeUrl;

    public function __construct(string $storeUrl)
    {
        $this->storeUrl = rtrim($storeUrl, '/');
    }

    public function of(OrderView $order): string
    {
        $id = rawurlencode($order->orderId);

        return null === $order->accessToken
            ? \sprintf('%s/konto/zamowienia/%s', $this->storeUrl, $id)
            : \sprintf('%s/zamowienie/%s#%s', $this->storeUrl, $id, $order->accessToken);
    }

    /**
     * The paragraph that ends every e-mail of the order.
     */
    public function paragraph(OrderView $order): string
    {
        return "\nStatus zamówienia, numer przesyłki i historia: ".$this->of($order)."\n";
    }
}
