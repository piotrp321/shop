<?php

declare(strict_types=1);

namespace App\PaymentSimulator;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Opens the transactions of the two providers for the shop, which calls it in the process (the demo adapters of
 * Payment), in the open transaction of the caller: a rollback of the start of a payment also drops its transaction
 * here. Cancelling one is the command CancelTransaction (the lock of its row against the decision of the customer).
 */
final readonly class Sessions
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        #[Autowire(env: 'PAYMENT_SIMULATOR_PUBLIC_URL')]
        private string $publicUrl,
    ) {
    }

    /**
     * @return array{string, string} the id of the transaction and the address of its payment page
     */
    public function openTransfer(string $reference, int $amount, string $currency, string $returnUrl, \DateTimeImmutable $expiresAt): array
    {
        return $this->open(Transaction::openTransfer(Uuid::v4()->toRfc4122(), $reference, $amount, $currency, $returnUrl, $expiresAt, $this->now()));
    }

    /**
     * @return array{string, string} the id of the session and the address of its payment page
     */
    public function openCard(string $reference, int $amount, string $currency, string $successUrl, string $cancelUrl, \DateTimeImmutable $expiresAt): array
    {
        return $this->open(Transaction::openCard(Uuid::v4()->toRfc4122(), $reference, $amount, $currency, $successUrl, $cancelUrl, $expiresAt, $this->now()));
    }

    /**
     * @return array{string, string}
     */
    private function open(Transaction $transaction): array
    {
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();

        return [$transaction->id, rtrim($this->publicUrl, '/').'/payment-simulator/'.$transaction->provider->value.'/pay/'.$transaction->id];
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
