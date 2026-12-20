<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/exports. Both keys are required; the filters are checked against the grid's rules by the
 * export source of the type.
 */
final readonly class CreateExportRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Rodzaj eksportu jest wymagany.'),
            new Assert\Type('string', message: 'Rodzaj eksportu musi być tekstem.'),
        ])]
        public mixed $type,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Filtry są wymagane.'),
            new Assert\Type('array', message: 'Filtry muszą być obiektem.'),
        ])]
        public mixed $filters,
    ) {
    }
}
