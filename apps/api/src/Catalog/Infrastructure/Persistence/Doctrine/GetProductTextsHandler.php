<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Query\GetProductTexts;
use App\Catalog\Application\Query\ProductTexts;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Read with DBAL by the primary key: one query for a page of at most GetProductTexts::MAX_IDS products.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductTextsHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array<string, ProductTexts> by product id
     */
    public function __invoke(GetProductTexts $query): array
    {
        if (\count($query->productIds) > GetProductTexts::MAX_IDS) {
            throw new \InvalidArgumentException(\sprintf('At most %d products at once.', GetProductTexts::MAX_IDS));
        }
        $ids = array_values(array_filter($query->productIds, Uuid::isValid(...)));
        if ([] === $ids) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, brand, short_description, description FROM catalog_product WHERE id = ANY(CAST(:ids AS uuid[]))',
            ['ids' => '{'.implode(',', $ids).'}'],
        );
        $texts = [];
        foreach ($rows as $row) {
            \assert(\is_string($row['id']) && \is_string($row['brand']) && \is_string($row['short_description']) && \is_string($row['description']));
            $texts[$row['id']] = new ProductTexts($row['brand'], $row['short_description'], $row['description']);
        }

        return $texts;
    }
}
