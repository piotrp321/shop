<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/stock-transfers/{id}/status-changes. Both keys are required.
 */
final readonly class ChangeStockTransferStatusRequest
{
    public const array TRANSITIONS = ['dispatch', 'receive', 'cancel'];

    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wybierz zmianę statusu.'),
            new Assert\Type('string', message: 'Wybierz zmianę statusu: wydanie, przyjęcie albo anulowanie.'),
            new Assert\Choice(choices: self::TRANSITIONS, message: 'Wybierz zmianę statusu: wydanie, przyjęcie albo anulowanie.'),
        ])]
        public mixed $transition,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja przesunięcia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja przesunięcia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja przesunięcia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
    ) {
    }
}
