<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

final readonly class BackofficeProduct
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public \DateTimeImmutable $updatedAt,
        /** The "from" price of the document in grosze, the key of the price sort; null from the database and without a buyable variant. */
        public ?int $fromGross = null,
        /** The rest of the row of the panel's list, from the document; null from the database. */
        public ?IndexedProductRow $row = null,
    ) {
    }
}
