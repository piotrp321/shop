<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Shared\Domain\Exception\InvalidInput;

final class ImportFileTooLarge extends \RuntimeException implements InvalidInput
{
    public function __construct(int $maxBytes)
    {
        parent::__construct(\sprintf('Plik importu może mieć najwyżej %d MB. Podziel go na mniejsze.', intdiv($maxBytes, 1024 * 1024)));
    }
}
