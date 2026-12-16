<?php

declare(strict_types=1);

namespace App\Customer\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The customer already has Wishlist::LIMIT favourite products (409).
 */
final class WishlistLimitReached extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/wishlist-limit-reached';

    public function __construct()
    {
        parent::__construct(\sprintf('Możesz mieć najwyżej %d ulubionych produktów. Usuń któryś, aby dodać nowy.', Wishlist::LIMIT));
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
