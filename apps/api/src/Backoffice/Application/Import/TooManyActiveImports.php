<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Shared\Domain\Exception\TooManyRequests;

final class TooManyActiveImports extends \RuntimeException implements TooManyRequests
{
    public function __construct(int $limit)
    {
        parent::__construct(\sprintf('Masz już %d importy w toku. Poczekaj, aż któryś się zakończy, albo anuluj go.', $limit));
    }
}
