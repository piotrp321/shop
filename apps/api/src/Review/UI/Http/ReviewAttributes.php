<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

/**
 * The attribute of ReviewVoter (Infrastructure): the controllers only know its name.
 */
final class ReviewAttributes
{
    public const string MODERATE_REVIEWS = 'MODERATE_REVIEWS';
}
