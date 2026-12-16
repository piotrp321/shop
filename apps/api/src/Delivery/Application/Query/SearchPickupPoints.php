<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

/**
 * The points whose postal code or city (without letter case) begins with the text, at most LIMIT (D7).
 */
final readonly class SearchPickupPoints
{
    public const int MIN_LENGTH = 2;
    public const int MAX_LENGTH = 60;
    public const int LIMIT = 20;

    public function __construct(public string $query)
    {
    }
}
