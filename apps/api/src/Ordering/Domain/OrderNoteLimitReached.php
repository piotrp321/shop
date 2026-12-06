<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The order has OrderNote::MAX_PER_ORDER notes already.
 */
final class OrderNoteLimitReached extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/order-note-limit';

    public function __construct()
    {
        parent::__construct(\sprintf('Zamówienie ma już %d notatek, więcej nie można dodać.', OrderNote::MAX_PER_ORDER));
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
