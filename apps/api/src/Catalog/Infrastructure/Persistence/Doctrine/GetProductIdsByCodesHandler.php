<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Query\GetProductIdsByCodes;
use App\Catalog\Domain\Product\ProductCode;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One read of the unique index of the code; a product stored without a code has the code of its id (K3), so a code of
 * that form is looked up by the primary key too.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductIdsByCodesHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array<string, string> the product id by code
     */
    public function __invoke(GetProductIdsByCodes $query): array
    {
        if (\count($query->codes) > GetProductIdsByCodes::MAX_CODES) {
            throw new \InvalidArgumentException(\sprintf('At most %d codes.', GetProductIdsByCodes::MAX_CODES));
        }
        $codes = array_values(array_unique($query->codes));
        if ([] === $codes) {
            return [];
        }
        $idCodes = array_values(array_filter($codes, static fn (string $code): bool => ProductCode::stored($code)->hasTheFormOfAnId()));
        $idList = '{'.implode(',', array_map(static fn (string $code): string => strtolower(substr($code, 0, 8).'-'.substr($code, 8, 4).'-'.substr($code, 12, 4).'-'.substr($code, 16, 4).'-'.substr($code, 20)), $idCodes)).'}';

        $ids = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, code FROM catalog_product WHERE code IN (:codes)
             UNION ALL
             SELECT id, upper(replace(CAST(id AS text), \'-\', \'\')) FROM catalog_product WHERE code IS NULL AND id = ANY(CAST(:ids AS uuid[]))',
            ['codes' => $codes, 'ids' => $idList],
            ['codes' => ArrayParameterType::STRING],
        ) as $row) {
            \assert(\is_string($row['id']) && \is_string($row['code']));
            $ids[$row['code']] = $row['id'];
        }

        return $ids;
    }
}
