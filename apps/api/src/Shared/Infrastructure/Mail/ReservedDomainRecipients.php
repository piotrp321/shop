<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Mail;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;

/**
 * No e-mail goes to the domains reserved for examples (RFC 2606: example.com, example.net, example.org and their
 * subdomains; docs/features/demo-traffic/spec.md, D4): the contacts of the demo data have them, and a message to them
 * would only bounce at the provider. Such recipients leave the envelope; a message left without one is not sent.
 * Every mail of the API passes the Mailer, so this is the one place of the rule. On only where the mail leaves the
 * cluster (MAIL_DROP_RESERVED_DOMAINS, set by the chart with Brevo): Mailpit keeps such mail for the tests.
 */
final readonly class ReservedDomainRecipients
{
    private const array RESERVED = ['example.com', 'example.net', 'example.org'];

    public function __construct(
        #[Autowire('%env(bool:MAIL_DROP_RESERVED_DOMAINS)%')]
        private bool $enabled,
    ) {
    }

    #[AsEventListener]
    public function __invoke(MessageEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }
        $envelope = $event->getEnvelope();
        $kept = array_values(array_filter($envelope->getRecipients(), static fn (Address $address): bool => !self::isReserved($address->getAddress())));
        if ([] === $kept) {
            $event->reject();

            return;
        }
        $envelope->setRecipients($kept);
    }

    public static function isReserved(string $address): bool
    {
        $at = strrpos($address, '@');
        if (false === $at) {
            return false;
        }
        $domain = rtrim(strtolower(substr($address, $at + 1)), '.');
        foreach (self::RESERVED as $reserved) {
            if ($domain === $reserved || str_ends_with($domain, '.'.$reserved)) {
                return true;
            }
        }

        return false;
    }
}
