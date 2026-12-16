<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/stock-transfers/{id}/status-changes. Both keys are required.
 */
#[OA\Schema(description: 'A transition of a transfer, based on the version the staff member saw.', required: ['transition', 'version'])]
final readonly class ChangeStockTransferStatusRequest
{
    public const array TRANSITIONS = ['dispatch', 'receive', 'cancel'];

    public function __construct(
        #[OA\Property(type: 'string', description: '`dispatch` (created → in_transit: the units leave the source), `receive` (in_transit → received: they come into the destination), `cancel` (created or in_transit → cancelled: units in transit come back into the source).', enum: self::TRANSITIONS)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wybierz zmianę statusu.'),
            new Assert\Type('string', message: 'Wybierz zmianę statusu: wydanie, przyjęcie albo anulowanie.'),
            new Assert\Choice(choices: self::TRANSITIONS, message: 'Wybierz zmianę statusu: wydanie, przyjęcie albo anulowanie.'),
        ])]
        public mixed $transition,
        #[OA\Property(type: 'integer', description: 'The `version` of the transfer the change is based on.', minimum: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja przesunięcia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja przesunięcia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja przesunięcia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
    ) {
    }
}
