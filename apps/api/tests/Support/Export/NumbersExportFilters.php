<?php

declare(strict_types=1);

namespace App\Tests\Support\Export;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The filters of NumbersExportSource: how many rows, and the page after which the snapshot is lost (empty: never).
 */
final readonly class NumbersExportFilters
{
    public function __construct(
        #[Assert\Regex('/^[0-9]{1,4}$/D', message: 'Liczba wierszy to liczba całkowita od 0 do 9999.')]
        public string $count = '0',
        #[Assert\Regex('/^[0-9]{0,4}$/D', message: 'Numer strony to liczba całkowita.')]
        public string $loseSnapshotAfter = '',
    ) {
    }
}
