<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Demo;

use App\Content\Application\Port\ContentReset;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Empties the four tables of Content (the demo seed only; nothing references them) and forgets the records the unit of
 * work holds, so the rows written after it are not taken for the deleted ones.
 */
final readonly class DbalContentReset implements ContentReset
{
    public function __construct(private Connection $connection, private EntityManagerInterface $entityManager)
    {
    }

    public function reset(): void
    {
        foreach (['content_banner', 'content_home_section', 'content_featured_category', 'content_page'] as $table) {
            $this->connection->executeStatement('DELETE FROM '.$table);
        }
        $this->entityManager->clear();
    }
}
