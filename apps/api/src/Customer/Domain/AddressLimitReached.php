<?php

declare(strict_types=1);

namespace App\Customer\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The customer already has AddressBook::LIMIT saved addresses (409).
 */
final class AddressLimitReached extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/address-limit-reached';

    public function __construct()
    {
        parent::__construct(\sprintf('Możesz zapisać najwyżej %d adresów. Usuń jeden z nich, aby dodać nowy.', AddressBook::LIMIT));
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
