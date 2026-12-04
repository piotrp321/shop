<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Application\Port\OrderPaymentFacts;
use App\Ordering\Domain\Currency;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderDelivery;
use App\Ordering\Domain\OrderDeliveryShare;
use App\Ordering\Domain\OrderId;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalOrderPaymentFactsReader;
use App\Ordering\Infrastructure\Persistence\Doctrine\DoctrineOrderRepository;
use App\Tests\Unit\Ordering\OrderExamples;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * DbalOrderPaymentFactsReader on shop_test (rolled back after each test): the facts of a stored order equal those of
 * its aggregate, read from the order row alone.
 */
final class DbalOrderPaymentFactsReaderTest extends KernelTestCase
{
    private DoctrineOrderRepository $orders;
    private DbalOrderPaymentFactsReader $reader;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->orders = new DoctrineOrderRepository($entityManager);
        $this->reader = new DbalOrderPaymentFactsReader($entityManager->getConnection());
    }

    public function testTheFactsOfAGuestOrderWithADeliveryEqualTheAggregate(): void
    {
        $delivery = OrderDelivery::of(OrderExamples::DELIVERY_METHOD, 'Kurier standardowy', 'https://tracking.example.com/{numer}', 1_999, [
            OrderDeliveryShare::of(0, 1_999, 1_999, 0, Currency::PLN),
        ], Currency::PLN);
        $order = OrderExamples::placed(delivery: $delivery);
        $this->orders->add($order);

        self::assertEquals(self::factsOf($order), $this->reader->find($order->id()));
    }

    public function testTheFactsOfACustomerOrderEqualTheAggregate(): void
    {
        $order = OrderExamples::placed(byCustomer: true);
        $this->orders->add($order);

        self::assertEquals(self::factsOf($order), $this->reader->find($order->id()));
    }

    public function testAnUnknownOrderHasNoFacts(): void
    {
        self::assertNull($this->reader->find(OrderId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000ff')));
    }

    private static function factsOf(Order $order): OrderPaymentFacts
    {
        return new OrderPaymentFacts(
            $order->id(),
            $order->number()->toString(),
            $order->owner(),
            $order->accessToken(),
            $order->status(),
            $order->totals()->gross()->amount(),
            $order->totals()->gross()->currency()->value,
            $order->paymentDeadline(),
        );
    }
}
