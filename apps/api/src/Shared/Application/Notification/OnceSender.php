<?php

declare(strict_types=1);

namespace App\Shared\Application\Notification;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

/**
 * Sends one email of a subject at most once at a time and never again once it went out, for the email handlers of the
 * events (outside a transaction; every step of the ledger takes effect at once): claim the sending, send, mark it sent.
 *
 * A sending another handler holds is retried one second after the end of its lease, however many times that takes
 * (a held claim is no failure of the message): by then the holder has marked the email sent, released the claim or
 * died and let the lease expire. A failed sending releases the claim and the failure goes on to the retries of the
 * transport. A handler that dies between sending and marking makes the next one send again after the lease.
 */
final readonly class OnceSender
{
    public function __construct(private NotificationLedger $ledger)
    {
    }

    /**
     * @param \Closure(): \DateTimeImmutable $now  the clock of the caller, read at the claim and at the mark
     * @param \Closure(): void               $send sends the email; a failure of the mail transport is thrown
     *
     * @throws RecoverableMessageHandlingException another handler holds the sending; retried after its lease
     * @throws \Throwable                          what $send threw; the claim is released and Messenger retries
     */
    public function send(string $subjectId, string $kind, \Closure $now, \Closure $send): void
    {
        $claimedAt = $now();
        $claim = $this->ledger->claim($subjectId, $kind, $claimedAt);
        if ($claim->isAlreadySent()) {
            return;
        }
        $heldUntil = $claim->heldUntil();
        if (null !== $heldUntil) {
            throw new RecoverableMessageHandlingException(\sprintf('The %s email of "%s" is being sent by another handler until %s.', $kind, $subjectId, $heldUntil->format(\DATE_ATOM)), retryDelay: self::delayUntilAfter($heldUntil, $claimedAt));
        }

        try {
            $send();
        } catch (\Throwable $failure) {
            $this->ledger->release($subjectId, $kind);

            throw $failure;
        }
        $this->ledger->markSent($subjectId, $kind, $now());
    }

    /**
     * Milliseconds from $now to one second after $until.
     */
    private static function delayUntilAfter(\DateTimeImmutable $until, \DateTimeImmutable $now): int
    {
        $microseconds = ((int) $until->format('U') - (int) $now->format('U') + 1) * 1_000_000
            + (int) $until->format('u') - (int) $now->format('u');

        return max(0, intdiv($microseconds + 999, 1000));
    }
}
