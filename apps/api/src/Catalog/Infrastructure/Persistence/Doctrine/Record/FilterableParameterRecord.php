<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\ORM\Mapping as ORM;

/**
 * A name on the global list of the parameters the store filters by (docs/features/es-index/spec.md, D3). Only defines the
 * schema: DbalProductSearchSource reads the list, the seed and the demo data generator fill it. A parameter of a product
 * is on the list when its comparison key (ProductParameter::keyOfName()) is a name_key here; its token in the search
 * index carries the name of this row, so products that write the name in another case share one facet value.
 */
#[ORM\Entity]
#[ORM\Table(name: 'catalog_filterable_parameter')]
class FilterableParameterRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'name_key', type: 'text')]
        public readonly string $nameKey,
        #[ORM\Column(type: 'string', length: 60)]
        public readonly string $name,
    ) {
    }
}
