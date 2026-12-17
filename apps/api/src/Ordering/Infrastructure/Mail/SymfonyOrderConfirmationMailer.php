<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Mail;

use App\Ordering\Application\OrderConfirmationText;
use App\Ordering\Application\OrderStatusLink;
use App\Ordering\Application\Port\OrderConfirmationMailer;
use App\Ordering\Application\View\OrderView;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Sends the confirmation as a plain-text email with its HTML layout (OrderMailHtml) through the mail transport (SMTP, `MAILER_DSN`). The mailer has no
 * message bus (`framework.mailer.message_bus: false`), so send() returns only after the transport accepted the mail,
 * and a transport failure is thrown to the caller (TransportExceptionInterface).
 */
final readonly class SymfonyOrderConfirmationMailer implements OrderConfirmationMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private OrderConfirmationText $text,
        private OrderStatusLink $link,
        private OrderMailHtml $html,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
    ) {
    }

    public function send(OrderView $order): void
    {
        $subject = $this->text->subject($order);
        $body = $this->text->body($order);
        $this->mailer->send(
            (new Email())
                ->from(Address::create($this->from))
                ->to($order->email)
                ->subject($subject)
                ->text($body.$this->link->paragraph($order))
                ->html($this->html->render($subject, $body, $this->link->of($order))),
        );
    }
}
