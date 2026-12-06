<?php

declare(strict_types=1);

namespace App\PaymentSimulator;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Opens and cancels the transactions of the two providers for the shop, which calls it in the process (the demo
 * adapters of Payment), in the open transaction of the caller: a rollback of the start or the closing of a payment
 * also undoes what it did here.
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
    public function open(Provider $provider, string $reference, int $amount, string $currency, string $returnUrl, \DateTimeImmutable $expiresAt): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $transaction = Transaction::open(Uuid::v4()->toRfc4122(), $provider, $reference, $amount, $currency, $returnUrl, $expiresAt, $now);
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();

        return [$transaction->id, rtrim($this->publicUrl, '/').'/payment-simulator/'.$provider->value.'/pay/'.$transaction->id];
    }

    /**
     * Cancels a transaction under the lock of its row (see {@see DecideTransactionHandler}), so the decision of the
     * customer and the cancellation run one after the other: an open transaction is cancelled and can no longer be
     * paid, a decided one stays as it is. Needs the open transaction of the caller (a handler of command.bus): the lock
     * holds until it commits.
     *
     * @return CancelResult|null null: the provider has no such transaction
     */
    public function cancel(string $id, Provider $provider): ?CancelResult
    {
        $transaction = Transactions::lock($this->entityManager, $id, $provider);
        if (null === $transaction) {
            return null;
        }
        $result = $transaction->cancel();
        $this->entityManager->flush();

        return $result;
    }
}
