<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

final readonly class GetBackofficeReturnRequest
{
    public function __construct(public string $requestId)
    {
    }
}
