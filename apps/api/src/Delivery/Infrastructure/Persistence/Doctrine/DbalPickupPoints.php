<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure\Persistence\Doctrine;

use App\Delivery\Application\Port\PickupPoints;
use App\Delivery\Application\Query\PickupPointView;
use Doctrine\DBAL\Connection;

/**
 * The points through DBAL: reads by the indexes of the migration (lower(city) and postal_code with text_pattern_ops),
 * writes only by the demo seed in one transaction.
 */
final readonly class DbalPickupPoints implements PickupPoints
{
    private const string COLUMNS = 'id, code, name, street, postal_code, city, opening_hours';

    public function __construct(private Connection $connection)
    {
    }

    public function search(string $prefix, int $limit): array
    {
        $like = addcslashes(mb_strtolower($prefix), '\\%_').'%';
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM delivery_pickup_point
             WHERE lower(city) LIKE :like OR postal_code LIKE :like
             ORDER BY city, code LIMIT :limit',
            ['like' => $like, 'limit' => $limit],
        );

        return array_map(self::view(...), $rows);
    }

    public function get(string $id): ?PickupPointView
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM delivery_pickup_point WHERE id = ?', [$id]);

        return false === $row ? null : self::view($row);
    }

    public function replace(array $points): void
    {
        $this->connection->transactional(static function (Connection $connection) use ($points): void {
            $connection->executeStatement('DELETE FROM delivery_pickup_point');
            foreach (array_chunk($points, 500) as $chunk) {
                $values = [];
                $parameters = [];
                foreach ($chunk as $point) {
                    $values[] = '(?, ?, ?, ?, ?, ?, ?)';
                    array_push($parameters, $point->id, $point->code, $point->name, $point->street, $point->postalCode, $point->city, $point->openingHours);
                }
                $connection->executeStatement('INSERT INTO delivery_pickup_point ('.self::COLUMNS.') VALUES '.implode(', ', $values), $parameters);
            }
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function view(array $row): PickupPointView
    {
        [$id, $code, $name, $street, $postalCode, $city, $openingHours] = [$row['id'], $row['code'], $row['name'], $row['street'], $row['postal_code'], $row['city'], $row['opening_hours']];
        \assert(\is_string($id) && \is_string($code) && \is_string($name) && \is_string($street) && \is_string($postalCode) && \is_string($city) && \is_string($openingHours));

        return new PickupPointView($id, $code, $name, $street, $postalCode, $city, $openingHours);
    }
}
