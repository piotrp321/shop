<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\ProductSearchSource;
use App\Catalog\Application\Search\ProductSearchSnapshot;
use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Domain\Product\ProductParameter;
use App\Catalog\Domain\Product\ProductStatus;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class DbalProductSearchSource implements ProductSearchSource
{
    // One statement per page. The CTE applies LIMIT to catalog_product alone; categories and variants are joined only
    // to those rows, so LIMIT never counts joined rows. The main category is never in catalog_product_category. The
    // names of the categories on the paths come from one more statement per page (CATEGORY_NAMES_SQL), not from a
    // lateral join per product: the planner cannot use the key for "the main category OR an additional one", so such
    // a join scanned the whole category table for every product.
    // {cursor} is replaced with one of the three constant fragments below, never with input. The cursor is a plain
    // "id > CAST(:after AS uuid)" so it stays an index condition under a generic (prepared, pooled) plan too; an
    // "IS NULL OR" form would not, and paging a large catalog would scan from the start on every page.
    private const string PAGE_SQL = <<<'SQL'
        WITH page AS (
            SELECT id, name, public_id, short_description, primary_category_id, images, variant_axes, status, updated_at, version, first_published_at, brand, parameters, code
            FROM catalog_product
            {cursor}
            ORDER BY id
            LIMIT :limit
        )
        SELECT p.id, p.name, p.public_id, p.short_description, p.primary_category_id, p.images->0 AS main_image,
               main.path AS main_path, COALESCE(extra.ids, '[]') AS additional_ids, COALESCE(extra.paths, '[]') AS additional_paths,
               p.variant_axes, COALESCE(variants.list, '[]') AS variants, p.status,
               -- Microseconds since the epoch, exact (extract returns a numeric): the sort key of the admin list.
               CAST(extract(epoch FROM p.updated_at) * 1000000 AS bigint) AS updated_at_micros, p.version AS product_version,
               CAST(extract(epoch FROM p.first_published_at) * 1000000 AS bigint) AS first_published_at_micros,
               p.brand, p.parameters, p.code, main.name AS main_category_name, COALESCE(variants.skus, '[]') AS skus
        FROM page p
        JOIN catalog_category main ON main.id = p.primary_category_id
        LEFT JOIN LATERAL (
            SELECT json_agg(pc.category_id ORDER BY pc.category_id) AS ids, json_agg(c.path ORDER BY pc.category_id) AS paths
            FROM catalog_product_category pc
            JOIN catalog_category c ON c.id = pc.category_id
            WHERE pc.product_id = p.id
        ) extra ON true
        LEFT JOIN LATERAL (
            SELECT json_agg(json_build_object('id', v.id, 'values', v.option_values) ORDER BY v.position) AS list,
                   json_agg(v.sku ORDER BY v.position) FILTER (WHERE v.sku IS NOT NULL) AS skus
            FROM catalog_product_variant v
            WHERE v.product_id = p.id
        ) variants ON true
        ORDER BY p.id
        SQL;

    // The names of the categories on the paths of the products of a page, by primary key, in the order of their paths
    // (the collation of the column, as the documents always had them). The ids are validated UUIDs in a text array
    // parameter, never concatenated into the statement.
    private const string CATEGORY_NAMES_SQL = 'SELECT id, name FROM catalog_category WHERE id = ANY(CAST(:ids AS uuid[])) ORDER BY path';

    // The global list of filterable parameters is small (a list managed by hand) and read once per call, not per row.
    private const string FILTERABLE_SQL = 'SELECT name_key, name FROM catalog_filterable_parameter';

    private const string FIRST_PAGE_CURSOR = '';
    private const string NEXT_PAGE_CURSOR = 'WHERE id > CAST(:after AS uuid)';
    private const string BY_ID = 'WHERE id = CAST(:id AS uuid)';
    // The ids are validated UUIDs in a text array parameter, never concatenated into the statement.
    private const string BY_IDS = 'WHERE id = ANY(CAST(:ids AS uuid[]))';

    /**
     * The keys of the producer of an asynchronous rebuild: the primary key index alone, no joins.
     */
    public const string ID_PAGE_SQL = 'SELECT id FROM catalog_product WHERE id > CAST(:after AS uuid) ORDER BY id LIMIT :limit';
    private const string FIRST_ID_PAGE_SQL = 'SELECT id FROM catalog_product ORDER BY id LIMIT :limit';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * The statement for one page; exposed so a test can pin its query plan.
     */
    public static function pageSql(bool $afterCursor): string
    {
        return str_replace('{cursor}', $afterCursor ? self::NEXT_PAGE_CURSOR : self::FIRST_PAGE_CURSOR, self::PAGE_SQL);
    }

    public function find(string $id): ?ProductSearchSnapshot
    {
        $row = $this->connection->executeQuery(
            str_replace('{cursor}', self::BY_ID, self::PAGE_SQL),
            ['id' => ProductId::fromString($id)->toString(), 'limit' => 1],
            ['id' => ParameterType::STRING, 'limit' => ParameterType::INTEGER],
        )->fetchAssociative();

        return false === $row ? null : $this->toSnapshots([$row])[0];
    }

    public function findMany(array $ids): array
    {
        // ProductId validates the UUID format and lower-cases it; the database never sees a malformed id.
        $unique = array_values(array_unique(array_map(static fn (string $id): string => ProductId::fromString($id)->toString(), $ids)));
        if ([] === $unique) {
            return [];
        }

        $rows = $this->connection->executeQuery(
            str_replace('{cursor}', self::BY_IDS, self::PAGE_SQL),
            ['ids' => '{'.implode(',', $unique).'}', 'limit' => \count($unique)],
            ['ids' => ParameterType::STRING, 'limit' => ParameterType::INTEGER],
        )->fetchAllAssociative();

        return $this->toSnapshots($rows);
    }

    public function idsAfter(?string $afterId, int $limit): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The page limit must be at least 1.');
        }
        $after = null === $afterId ? null : ProductId::fromString($afterId)->toString();

        /** @var list<string> $ids */
        $ids = null === $after
            ? $this->connection->fetchFirstColumn(self::FIRST_ID_PAGE_SQL, ['limit' => $limit], ['limit' => ParameterType::INTEGER])
            : $this->connection->fetchFirstColumn(self::ID_PAGE_SQL, ['after' => $after, 'limit' => $limit], ['after' => ParameterType::STRING, 'limit' => ParameterType::INTEGER]);

        return $ids;
    }

    public function count(): int
    {
        $count = $this->connection->fetchOne('SELECT count(*) FROM catalog_product');
        \assert(\is_int($count));

        return $count;
    }

    public function page(?string $afterId, int $limit): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The page limit must be at least 1.');
        }

        // ProductId validates the UUID format and lower-cases it; the database never sees a malformed cursor.
        $after = null === $afterId ? null : ProductId::fromString($afterId)->toString();

        $rows = null === $after
            ? $this->connection->executeQuery(
                self::pageSql(false),
                ['limit' => $limit],
                ['limit' => ParameterType::INTEGER],
            )->fetchAllAssociative()
            : $this->connection->executeQuery(
                self::pageSql(true),
                ['after' => $after, 'limit' => $limit],
                ['after' => ParameterType::STRING, 'limit' => ParameterType::INTEGER],
            )->fetchAllAssociative();

        return $this->toSnapshots($rows);
    }

    /**
     * @param list<array<string, mixed>> $rows rows of PAGE_SQL
     *
     * @return list<ProductSearchSnapshot> in the order of the rows; two more statements for any rows, none for none
     */
    private function toSnapshots(array $rows): array
    {
        if ([] === $rows) {
            return [];
        }
        $paths = [];
        foreach ($rows as $row) {
            \assert(\is_string($row['main_path']) && \is_string($row['additional_paths']));
            /** @var list<string> $additionalPaths */
            $additionalPaths = json_decode($row['additional_paths'], true, flags: \JSON_THROW_ON_ERROR);
            $paths[] = [self::parsePath($row['main_path']), ...array_map(self::parsePath(...), $additionalPaths)];
        }
        $names = $this->categoryNames($paths);
        $filterable = $this->filterableNames();
        $snapshots = [];
        foreach ($rows as $i => $row) {
            $snapshots[] = $this->toSnapshot($row, $paths[$i], self::namesOnPaths($paths[$i], $names), $filterable);
        }

        return $snapshots;
    }

    /**
     * @param list<list<list<string>>> $paths the paths of every product, each from the root to the category inclusive
     *
     * @return array<string, array{int, string}> the position in the order of the paths and the name of every category on
     *                                           the paths, by its id; a category the table does not have is left out
     */
    private function categoryNames(array $paths): array
    {
        $ids = [];
        foreach ($paths as $ofProduct) {
            foreach ($ofProduct as $path) {
                foreach ($path as $id) {
                    if ('' !== $id) {
                        $ids[strtolower($id)] = true;
                    }
                }
            }
        }

        $names = [];
        foreach ($this->connection->fetchAllNumeric(self::CATEGORY_NAMES_SQL, ['ids' => '{'.implode(',', array_keys($ids)).'}']) as $position => [$id, $name]) {
            \assert(\is_string($id) && \is_string($name));
            $names[$id] = [$position, $name];
        }

        return $names;
    }

    /**
     * @param list<list<string>>                $paths the paths of one product
     * @param array<string, array{int, string}> $names {@see categoryNames()}
     *
     * @return list<string> the names of the categories on the paths, each once, in the order of their paths
     */
    private static function namesOnPaths(array $paths, array $names): array
    {
        $onPaths = [];
        foreach ($paths as $path) {
            foreach ($path as $id) {
                $name = $names[strtolower($id)] ?? null;
                if (null !== $name) {
                    $onPaths[$name[0]] = $name[1];
                }
            }
        }
        ksort($onPaths);

        return array_values($onPaths);
    }

    /**
     * @return array<string, string> the name of every filterable parameter by its comparison key
     */
    private function filterableNames(): array
    {
        $names = [];
        foreach ($this->connection->fetchAllNumeric(self::FILTERABLE_SQL) as [$key, $name]) {
            \assert(\is_string($key) && \is_string($name));
            $names[$key] = $name;
        }

        return $names;
    }

    /**
     * @param array<string, mixed>  $row
     * @param list<list<string>>    $paths         the paths of the product, the main category first
     * @param list<string>          $categoryNames the names of the categories on the paths
     * @param array<string, string> $filterable    the name of every filterable parameter by its comparison key
     */
    private function toSnapshot(array $row, array $paths, array $categoryNames, array $filterable): ProductSearchSnapshot
    {
        \assert(\is_string($row['id']) && \is_string($row['name']) && \is_int($row['public_id']) && \is_string($row['short_description']));
        \assert(\is_string($row['primary_category_id']) && \is_string($row['main_path']));
        \assert(\is_string($row['additional_ids']));
        \assert(\is_string($row['variant_axes']) && \is_string($row['variants']));
        \assert(\is_string($row['status']) && \is_int($row['updated_at_micros']) && \is_int($row['product_version']));
        \assert(null === $row['first_published_at_micros'] || \is_int($row['first_published_at_micros']));
        \assert(\is_string($row['brand']) && \is_string($row['parameters']));
        \assert((null === $row['code'] || \is_string($row['code'])) && \is_string($row['main_category_name']) && \is_string($row['skus']));

        /** @var list<string> $additionalIds */
        $additionalIds = json_decode($row['additional_ids'], true, flags: \JSON_THROW_ON_ERROR);
        /** @var list<string> $variantAxes */
        $variantAxes = json_decode($row['variant_axes'], true, flags: \JSON_THROW_ON_ERROR);
        /** @var list<array{id: string, values: list<string>}> $variants */
        $variants = json_decode($row['variants'], true, flags: \JSON_THROW_ON_ERROR);
        /** @var list<string> $skus */
        $skus = json_decode($row['skus'], true, flags: \JSON_THROW_ON_ERROR);
        $filterableParameters = [];
        foreach (ProductJsonColumns::parameters($row['parameters']) as $parameter) {
            // The comparison of the names of parameters of a product (ProductParameters), so a product that writes the
            // name in another case is on the list too; the token carries the name of the list.
            $name = $filterable[ProductParameter::keyOfName($parameter['name'])] ?? null;
            if (null !== $name) {
                $filterableParameters[] = ['name' => $name, 'value' => $parameter['value']];
            }
        }
        $mainImage = null;
        if (\is_string($row['main_image'])) {
            /** @var array{key: string, alt: string} $mainImage */
            $mainImage = json_decode($row['main_image'], true, flags: \JSON_THROW_ON_ERROR);
        }

        return new ProductSearchSnapshot(
            $row['id'],
            $row['name'],
            $row['public_id'],
            $row['short_description'],
            $row['primary_category_id'],
            $additionalIds,
            $paths,
            null === $mainImage ? null : ['key' => $mainImage['key'], 'alt' => $mainImage['alt']],
            $categoryNames,
            $variantAxes,
            $variants,
            ProductStatus::from($row['status']),
            $row['updated_at_micros'],
            $row['product_version'],
            $row['first_published_at_micros'],
            $row['brand'],
            $filterableParameters,
            $row['code'],
            $row['main_category_name'],
            $skus,
        );
    }

    /**
     * @return list<string> ids from the root to the category inclusive
     */
    private static function parsePath(string $path): array
    {
        return explode('/', trim($path, '/'));
    }
}
