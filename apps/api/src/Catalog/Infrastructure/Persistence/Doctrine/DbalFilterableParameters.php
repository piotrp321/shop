<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\FilterableParameters;
use App\Catalog\Domain\Product\ProductParameter;
use Doctrine\DBAL\Connection;

/**
 * DBAL instead of a record: a list of names without rules of its own; the key is the comparison of the names of the
 * parameters of a product (ProductParameter::keyOfName()), so DbalProductSearchSource finds a parameter written in
 * another case.
 */
final readonly class DbalFilterableParameters implements FilterableParameters
{
    public function __construct(private Connection $connection)
    {
    }

    public function add(array $names): void
    {
        foreach ($names as $name) {
            $this->connection->executeStatement(
                'INSERT INTO catalog_filterable_parameter (name_key, name) VALUES (:key, :name) ON CONFLICT (name_key) DO NOTHING',
                ['key' => ProductParameter::keyOfName($name), 'name' => $name],
            );
        }
    }

    public function all(): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn('SELECT name FROM catalog_filterable_parameter ORDER BY name_key');
    }

    public function lock(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('The lock of the filterable parameters needs a transaction.');
        }
        // EXCLUSIVE lets the reads of the documents go on and stops another change until the commit.
        $this->connection->executeStatement('LOCK TABLE catalog_filterable_parameter IN EXCLUSIVE MODE');
    }

    public function insert(string $name): bool
    {
        return 1 === $this->connection->executeStatement(
            'INSERT INTO catalog_filterable_parameter (name_key, name) VALUES (:key, :name) ON CONFLICT (name_key) DO NOTHING',
            ['key' => ProductParameter::keyOfName($name), 'name' => $name],
        );
    }

    public function remove(string $name): bool
    {
        return 1 === $this->connection->executeStatement(
            'DELETE FROM catalog_filterable_parameter WHERE name_key = ?',
            [ProductParameter::keyOfName($name)],
        );
    }
}
