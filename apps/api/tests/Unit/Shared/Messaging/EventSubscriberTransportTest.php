<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Messaging;

use App\Invoicing\Application\EventHandler\SendInvoice;
use App\Invoicing\Infrastructure\Messaging\CorrectInvoiceOnReturn;
use App\Invoicing\Infrastructure\Messaging\IssueInvoiceOnShipment;
use App\Ordering\Application\EventHandler\SendOrderCancelled;
use App\Ordering\Application\EventHandler\SendOrderConfirmation;
use App\Ordering\Application\EventHandler\SendAccessLink;
use App\Ordering\Application\EventHandler\SendOrderShipped;
use App\Ordering\Application\EventHandler\SendPaymentReceived;
use App\Ordering\Application\EventHandler\SendReturnReceived;
use App\Ordering\Application\EventHandler\SendReturnRequestReceived;
use App\Ordering\Application\EventHandler\SendReturnRequestRejected;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Yaml\Yaml;

/**
 * Every domain event goes to `events`, and the events with an email go to `notifications` too
 * (docs/features/async-indexing/spec.md, D14). A subscriber of the catalog, the stock or the prices names `events`,
 * so it never runs for the copy in `notifications`; an email subscriber names `notifications`, so it never runs for the
 * copy in `events` and an email never waits behind `events`. The documents of Invoicing take the copy in
 * `notifications` too, so a backlog of `events` does not delay them (docs/features/invoicing/spec.md). A subscriber of
 * `notifications` whose event is not routed there would never run.
 */
final class EventSubscriberTransportTest extends TestCase
{
    private const array NOTIFICATIONS = [
        CorrectInvoiceOnReturn::class,
        IssueInvoiceOnShipment::class,
        SendInvoice::class,
        SendOrderCancelled::class,
        SendOrderConfirmation::class,
        SendOrderShipped::class,
        SendPaymentReceived::class,
        SendReturnReceived::class,
        SendReturnRequestReceived::class,
        SendReturnRequestRejected::class,
        SendAccessLink::class,
    ];

    public function testTheEmailSubscribersTakeOnlyNotificationsAndTheOthersOnlyEvents(): void
    {
        $subscribers = self::subscribers();

        self::assertNotEmpty($subscribers);
        foreach ($subscribers as $class => $transport) {
            $expected = \in_array($class, self::NOTIFICATIONS, true) ? 'notifications' : 'events';
            self::assertSame($expected, $transport, $class);
        }
        foreach (self::NOTIFICATIONS as $class) {
            self::assertArrayHasKey($class, $subscribers);
        }
    }

    public function testTheEventsRoutedToNotificationsAreTheEventsOfTheEmailSubscribers(): void
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 4).'/config/packages/messenger.yaml');
        $messenger = \is_array($config) && \is_array($config['framework'] ?? null) ? $config['framework']['messenger'] ?? null : null;
        self::assertIsArray($messenger);
        $routing = $messenger['routing'] ?? null;
        self::assertIsArray($routing);
        $routed = array_keys(array_filter($routing, static fn (mixed $target): bool => 'notifications' === $target || (\is_array($target) && \in_array('notifications', $target, true))));

        $handled = array_map(static function (string $class): string {
            $type = new \ReflectionMethod($class, '__invoke')->getParameters()[0]->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);

            return $type->getName();
        }, self::NOTIFICATIONS);
        $handled = array_values(array_unique($handled));

        sort($routed);
        sort($handled);
        self::assertSame($handled, $routed);
    }

    /**
     * @return array<class-string, string|null> the fromTransport of each #[AsMessageHandler(bus: 'event.bus')] in src
     */
    private static function subscribers(): array
    {
        $src = \dirname(__DIR__, 4).'/src';
        $subscribers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof \SplFileInfo);
            if ('php' !== $file->getExtension() || !str_contains((string) file_get_contents($file->getPathname()), 'AsMessageHandler')) {
                continue;
            }
            $class = 'App\\'.str_replace('/', '\\', substr($file->getPathname(), \strlen($src) + 1, -4));
            if (!class_exists($class)) {
                continue;
            }
            foreach (new \ReflectionClass($class)->getAttributes(AsMessageHandler::class) as $attribute) {
                $handler = $attribute->newInstance();
                if ('event.bus' === $handler->bus) {
                    $subscribers[$class] = $handler->fromTransport;
                }
            }
        }

        return $subscribers;
    }
}
