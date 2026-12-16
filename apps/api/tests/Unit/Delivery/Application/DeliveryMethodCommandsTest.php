<?php

declare(strict_types=1);

namespace App\Tests\Unit\Delivery\Application;

use App\Delivery\Application\Command\CreateDeliveryMethod;
use App\Delivery\Application\Command\CreateDeliveryMethodHandler;
use App\Delivery\Application\Port\Clock;
use App\Delivery\Application\Query\DeliveryMethodView;
use App\Delivery\Application\Query\GetDeliveryMethod;
use App\Delivery\Application\Query\GetDeliveryMethodHandler;
use App\Delivery\Domain\DeliveryMethodId;
use App\Tests\Support\Audit\RecordingAuditTrail;
use App\Tests\Unit\Delivery\DeliveryMethods;
use App\Tests\Unit\Delivery\InMemoryDeliveryMethodRepository;
use PHPUnit\Framework\TestCase;

/**
 * What the endpoint test (DeliveryMethodsEndpointTest) cannot see (docs/features/delivery/spec.md, W1): the time a method
 * is created at and that the inactive methods stored before do not count to the limit of 20 active ones.
 */
final class DeliveryMethodCommandsTest extends TestCase
{
    private const string ID = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8a01';
    private const string NOW = '2026-11-20T12:00:00+00:00';

    private InMemoryDeliveryMethodRepository $methods;
    private Clock $clock;

    protected function setUp(): void
    {
        $this->methods = new InMemoryDeliveryMethodRepository();
        $this->clock = new class implements Clock {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable(DeliveryMethodCommandsTest::nowText());
            }
        };
    }

    public static function nowText(): string
    {
        return self::NOW;
    }

    public function testACreatedMethodIsStoredWithItsValuesTrimmed(): void
    {
        $this->create(name: " Kurier\u{A0}", description: null, freeFrom: null, template: "\u{3000}");

        $method = $this->read(self::ID);
        self::assertEquals(new DeliveryMethodView(self::ID, 'Kurier', '', 1999, null, true, 10, null, 1), $method);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $this->methods->find(DeliveryMethodId::fromString(self::ID))?->createdAt());
    }

    public function testInactiveMethodsDoNotCountToTheLimit(): void
    {
        $this->storeActive(19);
        $this->methods->add(DeliveryMethods::stored(name: 'Wyłączona', active: false));

        $this->create();

        self::assertSame(20, $this->methods->countActive());
    }

    private function storeActive(int $count): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            $this->methods->add(DeliveryMethods::stored(name: 'Aktywna '.$i));
        }
    }

    private function create(string $name = 'Kurier', ?string $description = 'Dostawa w 2 dni', int $price = 1999, ?int $freeFrom = 29_900, bool $active = true, ?string $template = 'https://example.com/{numer}'): void
    {
        new CreateDeliveryMethodHandler($this->methods, $this->clock, new RecordingAuditTrail())(new CreateDeliveryMethod(self::ID, $name, $description, $price, $freeFrom, $active, 10, $template, 'courier'));
    }

    private function read(string $id): DeliveryMethodView
    {
        return new GetDeliveryMethodHandler($this->methods)(new GetDeliveryMethod($id));
    }
}
