<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The query of a page of the history of access.
 */
final readonly class AccessHistoryQuery
{
    public const int PAGE = 20;

    public function __construct(
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Kursor musi być identyfikatorem zmiany.'),
            new Assert\Uuid(message: 'Kursor musi być identyfikatorem zmiany.', versions: [], strict: true),
        ])]
        public mixed $before = null,
    ) {
    }

    public function before(): ?string
    {
        return \is_string($this->before) ? $this->before : null;
    }
}
