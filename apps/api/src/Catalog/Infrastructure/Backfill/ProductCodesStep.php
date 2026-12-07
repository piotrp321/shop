<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Backfill;

use App\Catalog\Domain\Product\ProductCode;
use App\Shared\Infrastructure\Backfill\BackfillStep;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * A step of app:backfill (CSV-TRANSFER, K3): the products stored before the code get the code of their id
 * ({@see ProductCode::ofId()}, the same text in SQL). In batches by id, each in its own transaction; a product saved
 * meanwhile already has its code and is left as it is.
 */
#[AsTaggedItem(priority: 250)]
final readonly class ProductCodesStep implements BackfillStep
{
    public function __construct(private Connection $connection, private int $batchSize = 10_000)
    {
    }

    public function name(): string
    {
        return 'catalog:product-codes';
    }

    public function run(\Closure $report): void
    {
        $after = '00000000-0000-0000-0000-000000000000';
        $filled = 0;
        while (true) {
            /** @var array{last: string|null, filled: int} $batch */
            $batch = $this->connection->fetchAssociative(
                "WITH batch AS (SELECT id FROM catalog_product WHERE id > CAST(:after AS uuid) ORDER BY id LIMIT :size),
                 filled AS (
                     UPDATE catalog_product p SET code = upper(replace(p.id::text, '-', ''))
                     FROM batch WHERE p.id = batch.id AND p.code IS NULL RETURNING p.id
                 )
                 SELECT (SELECT id::text FROM batch ORDER BY id DESC LIMIT 1) AS last, (SELECT count(*) FROM filled)::int AS filled",
                ['after' => $after, 'size' => $this->batchSize],
            );
            if (null === $batch['last']) {
                break;
            }
            $after = $batch['last'];
            $filled += $batch['filled'];
        }
        $report(\sprintf('gave %d product(s) the code of their id', $filled));
    }
}
