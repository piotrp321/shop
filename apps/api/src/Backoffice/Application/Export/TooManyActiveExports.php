<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Shared\Domain\Exception\TooManyRequests;

final class TooManyActiveExports extends \RuntimeException implements TooManyRequests
{
    public function __construct(int $limit)
    {
        parent::__construct(\sprintf('Masz już %d eksporty w toku. Poczekaj, aż któryś się zakończy, albo anuluj go.', $limit));
    }
}
