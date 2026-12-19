<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure;

use App\Shared\Infrastructure\Mail\ReservedDomainRecipients;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * docs/features/demo-traffic/spec.md, D4 and W9: no e-mail to the reserved example domains where the switch is on.
 */
final class ReservedDomainRecipientsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addresses(): iterable
    {
        yield 'example.com' => ['anna@example.com', true];
        yield 'example.net' => ['anna@example.net', true];
        yield 'example.org' => ['anna@example.org', true];
        yield 'subdomain' => ['anna@mail.example.org', true];
        yield 'upper case' => ['Anna@EXAMPLE.COM', true];
        yield 'trailing dot' => ['anna@example.com.', true];
        yield 'a real domain ending alike' => ['anna@myexample.com', false];
        yield 'a real domain starting alike' => ['anna@example.com.pl', false];
        yield 'a real domain' => ['anna@gmail.com', false];
        yield 'no domain' => ['anna', false];
    }

    #[DataProvider('addresses')]
    public function testTheReservedDomainsAreTheExampleDomainsAndTheirSubdomains(string $address, bool $reserved): void
    {
        self::assertSame($reserved, ReservedDomainRecipients::isReserved($address));
    }

    public function testOnlyTheRealRecipientsStayOnTheEnvelope(): void
    {
        $event = self::event('anna@example.com', 'jan@gmail.com', 'ewa@shop.example.org');

        new ReservedDomainRecipients(true)($event);

        self::assertFalse($event->isRejected());
        self::assertSame(['jan@gmail.com'], array_map(static fn (Address $a): string => $a->getAddress(), $event->getEnvelope()->getRecipients()));
    }

    public function testAMessageWithOnlyReservedRecipientsIsNotSent(): void
    {
        $event = self::event('anna@example.com');

        new ReservedDomainRecipients(true)($event);

        self::assertTrue($event->isRejected());
    }

    public function testSwitchedOffEveryRecipientStays(): void
    {
        $event = self::event('anna@example.com', 'jan@gmail.com');

        new ReservedDomainRecipients(false)($event);

        self::assertFalse($event->isRejected());
        self::assertCount(2, $event->getEnvelope()->getRecipients());
    }

    private static function event(string ...$recipients): MessageEvent
    {
        $email = new Email()->from('sklep@shop.test')->to(...$recipients)->subject('Zamówienie')->text('Treść');

        return new MessageEvent($email, Envelope::create($email), 'brevo+api://default');
    }
}
