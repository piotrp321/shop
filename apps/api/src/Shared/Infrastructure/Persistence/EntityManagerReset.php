<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Between the units of a long run (a console command over many orders, a batch of an import): forgets what the ORM
 * read for the previous unit, or replaces the entity manager when a failed write closed it. The registry resets the
 * manager service in place, so the repositories holding it get the new one, as the services resetter does between
 * messages.
 */
final readonly class EntityManagerReset
{
    public function __construct(private ManagerRegistry $registry)
    {
    }

    public function reset(): void
    {
        $manager = $this->registry->getManager();
        if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
            $this->registry->resetManager();

            return;
        }

        $manager->clear();
    }
}
