<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Mail;

use App\Invoicing\Application\InvoiceDocument;
use App\Invoicing\Application\Port\InvoiceMailer;
use App\Invoicing\Application\Port\InvoiceMailFailed;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Sends a document as plain text with its PDF attached through the mail transport, synchronously, like the emails of
 * the orders (no message bus, so a transport failure reaches the caller, as InvoiceMailFailed).
 */
final readonly class SymfonyInvoiceMailer implements InvoiceMailer
{
    public function __construct(
        private MailerInterface $mailer,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
    ) {
    }

    public function send(InvoiceDocument $document, string $email, string $pdf): void
    {
        try {
            $this->mailer->send(
                (new Email())
                    ->from(Address::create($this->from))
                    ->to($email)
                    ->subject($document->title())
                    ->text(self::body($document))
                    ->attach($pdf, $document->fileName(), 'application/pdf'),
            );
        } catch (TransportExceptionInterface $failure) {
            throw new InvoiceMailFailed('The mail transport did not take the email of the document.', previous: $failure);
        }
    }

    private static function body(InvoiceDocument $document): string
    {
        $invoice = $document->invoice;

        return implode("\n", [
            'Dzień dobry,',
            '',
            \sprintf('w załączniku przesyłamy %s.', lcfirst($document->title())),
            null === $document->corrected ? '' : \sprintf('Korekta dotyczy faktury nr %s.', $document->corrected->number()->toString()),
            '',
            'To dokument demonstracyjny sklepu, który nie prowadzi prawdziwej sprzedaży: nie jest fakturą VAT.',
            '',
            'Pozdrawiamy',
            $invoice->seller()->name,
        ]);
    }
}
