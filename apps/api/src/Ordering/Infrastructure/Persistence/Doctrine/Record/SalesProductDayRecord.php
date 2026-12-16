<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The sales of one product on one day of the Polish calendar, by the payments of its orders: the pieces, the net and the
 * gross of its lines (docs/features/sales-reports/spec.md). Only defines the schema: DbalSalesHours writes the rows and
 * the report reads them by DBAL. The migration adds the CHECK constraint of the numbers.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ordering_sales_product_day')]
class SalesProductDayRecord
{
    #[ORM\Column(type: Types::BIGINT)]
    public int $quantity = 0;

    /** In grosze. */
    #[ORM\Column(type: Types::BIGINT)]
    public int $net = 0;

    /** In grosze. */
    #[ORM\Column(type: Types::BIGINT)]
    public int $gross = 0;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $day,
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public readonly string $productId,
    ) {
    }
}
