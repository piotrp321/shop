<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Application\Notification\NotificationClaim;
use App\Shared\Application\Notification\NotificationLedger;

/**
 * The sending lease as DbalNotificationLedger keeps it, in memory: a claim holds the sending for LEASE unless the
 * email went out or another claim has not expired.
 */
final class InMemoryNotificationLedger implements NotificationLedger
{
    /** @var array<string, array{claimedUntil: ?\DateTimeImmutable, sentAt: ?\DateTimeImmutable}> */
    private array $rows = [];

    /** @var list<string> "<kind> <subject id>" of every release, in order */
    public array $releases = [];

    public function claim(string $subjectId, string $kind, \DateTimeImmutable $now): NotificationClaim
    {
        $key = self::key($subjectId, $kind);
        $row = $this->rows[$key] ?? ['claimedUntil' => null, 'sentAt' => null];
        if (null !== $row['sentAt']) {
            return NotificationClaim::alreadySent();
        }
        if (null !== $row['claimedUntil'] && $row['claimedUntil'] > $now) {
            return NotificationClaim::inProgress($row['claimedUntil']);
        }
        $this->rows[$key] = ['claimedUntil' => $now->modify(self::LEASE), 'sentAt' => null];

        return NotificationClaim::claimed();
    }

    public function markSent(string $subjectId, string $kind, \DateTimeImmutable $now): void
    {
        $key = self::key($subjectId, $kind);
        $this->rows[$key] = ['claimedUntil' => null, 'sentAt' => $this->rows[$key]['sentAt'] ?? $now];
    }

    public function release(string $subjectId, string $kind): void
    {
        $key = self::key($subjectId, $kind);
        $this->releases[] = $key;
        if (isset($this->rows[$key]) && null === $this->rows[$key]['sentAt']) {
            $this->rows[$key]['claimedUntil'] = null;
        }
    }

    public function sentAt(string $subjectId, string $kind): ?\DateTimeImmutable
    {
        return $this->rows[self::key($subjectId, $kind)]['sentAt'] ?? null;
    }

    public function claimedUntil(string $subjectId, string $kind): ?\DateTimeImmutable
    {
        return $this->rows[self::key($subjectId, $kind)]['claimedUntil'] ?? null;
    }

    /**
     * Whether anything was ever claimed or marked for the subject.
     */
    public function touched(string $subjectId): bool
    {
        foreach (array_keys($this->rows) as $key) {
            if (str_ends_with($key, ' '.$subjectId)) {
                return true;
            }
        }

        return false;
    }

    private static function key(string $subjectId, string $kind): string
    {
        return $kind.' '.$subjectId;
    }
}
