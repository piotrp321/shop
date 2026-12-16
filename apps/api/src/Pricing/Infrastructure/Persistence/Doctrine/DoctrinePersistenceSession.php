<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Persistence\Doctrine;

use App\Pricing\Application\Port\PersistenceSession;
use App\Shared\Infrastructure\Persistence\EntityManagerReset;

/**
 * Clears the entity manager, or replaces it when a failed write closed it (EntityManagerReset).
 */
final readonly class DoctrinePersistenceSession implements PersistenceSession
{
    public function __construct(private EntityManagerReset $entityManagerReset)
    {
    }

    public function reset(): void
    {
        $this->entityManagerReset->reset();
    }
}
