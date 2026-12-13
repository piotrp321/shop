<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\ParameterProductIds;
use App\Catalog\Domain\Product\ProductParameter;
use Doctrine\DBAL\Connection;

/**
 * Pages of products by the primary key, the parameters compared in PHP by the comparison of ProductParameters: the same
 * key as the documents of the index (DbalProductSearchSource), which SQL could only imitate. A page of 5000 rows reads
 * the index of the key and the parameters, without a sort.
 */
final readonly class DbalParameterProductIds implements ParameterProductIds
{
    public function __construct(private Connection $connection)
    {
    }

    public function after(string $parameterKey, ?string $afterId, int $scan): array
    {
        $rows = null === $afterId
            ? $this->connection->fetchAllAssociative('SELECT id, parameters FROM catalog_product ORDER BY id LIMIT ?', [$scan])
            : $this->connection->fetchAllAssociative('SELECT id, parameters FROM catalog_product WHERE id > ? ORDER BY id LIMIT ?', [$afterId, $scan]);
        if ([] === $rows) {
            return [[], null];
        }

        $ids = [];
        foreach ($rows as $row) {
            \assert(\is_string($row['id']));
            foreach (ProductJsonColumns::parameters($row['parameters']) as $parameter) {
                if (ProductParameter::keyOfName($parameter['name']) === $parameterKey) {
                    $ids[] = $row['id'];
                    break;
                }
            }
        }

        return [$ids, $row['id']];
    }
}
