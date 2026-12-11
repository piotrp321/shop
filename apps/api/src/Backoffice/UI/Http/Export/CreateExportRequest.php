<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/exports. Both keys are required; the filters are checked against the grid's rules by the
 * export source of the type.
 */
#[OA\Schema(description: 'A new CSV export of a grid of the panel.', required: ['type', 'filters'])]
final readonly class CreateExportRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: 'The grid: `products`, `prices`, `stock`, `orders`, `customers`, `payment_refunds`, `return_requests`, `reviews`, `promotions`, `discount_codes`, `delivery_methods`, `warehouses` or `sales_report` (the days of the sales report).', example: 'products')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Rodzaj eksportu jest wymagany.'),
            new Assert\Type('string', message: 'Rodzaj eksportu musi być tekstem.'),
        ])]
        public mixed $type,
        #[OA\Property(
            type: 'object',
            description: 'The filters and the search of the grid\'s list, by the names of its query parameters, every value a text (an empty object: no filter). '
                .'An unknown name or a value that is not a text is a 422 at `filters.<name>`, as is a value the list refuses.',
            additionalProperties: new OA\AdditionalProperties(type: 'string'),
            example: ['status' => 'published', 'q' => 'kurtka'],
        )]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Filtry są wymagane.'),
            new Assert\Type('array', message: 'Filtry muszą być obiektem.'),
        ])]
        public mixed $filters,
    ) {
    }
}
