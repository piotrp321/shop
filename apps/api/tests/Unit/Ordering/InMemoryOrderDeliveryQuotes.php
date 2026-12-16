<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering;

use App\Ordering\Application\Port\OrderDeliveryQuotes;
use App\Ordering\Application\Port\QuotedDeliveryMethod;

/**
 * The active methods of Delivery with their price and threshold (the cost for the goods is Pricing's quote); a
 * disabled or unknown method is not returned.
 */
final class InMemoryOrderDeliveryQuotes implements OrderDeliveryQuotes
{
    /** @var array<string, array{name: string, template: ?string, price: int, freeFrom: ?int, active: bool, pickup: bool}> */
    private array $methods = [];
    /** @var array<string, array{code: string, name: string, street: string, postalCode: string, city: string, openingHours: string}> */
    private array $points = [];
    /** @var list<string> the method id of each read */
    public array $asked = [];

    public function __construct(private readonly Journal $journal)
    {
    }

    public function define(string $methodId, string $name, int $price, ?int $freeFrom = null, ?string $template = null, bool $pickup = false): self
    {
        $this->methods[$methodId] = ['name' => $name, 'template' => $template, 'price' => $price, 'freeFrom' => $freeFrom, 'active' => true, 'pickup' => $pickup];

        return $this;
    }

    public function disable(string $methodId): void
    {
        $this->methods[$methodId]['active'] = false;
    }

    public function method(string $methodId): ?QuotedDeliveryMethod
    {
        $this->journal->record('delivery');
        $this->asked[] = $methodId;
        $method = $this->methods[$methodId] ?? null;
        if (null === $method || !$method['active']) {
            return null;
        }

        return new QuotedDeliveryMethod($methodId, $method['name'], $method['template'], $method['price'], $method['pickup'], $method['freeFrom']);
    }

    public function point(string $pointId, string $code): self
    {
        $this->points[$pointId] = ['code' => $code, 'name' => 'Automat paczkowy '.$code, 'street' => 'ul. Długa 5', 'postalCode' => '00-950', 'city' => 'Warszawa', 'openingHours' => 'całodobowo'];

        return $this;
    }

    public function pickupPoint(string $pointId): ?array
    {
        $this->journal->record('pickup point');

        return $this->points[$pointId] ?? null;
    }
}
