<?php

declare(strict_types=1);

namespace App\Customer\Application\Query;

use App\Customer\Domain\AddressBook;

final readonly class AddressView
{
    public function __construct(
        public string $id,
        public string $fullName,
        public string $phone,
        public string $street,
        public string $postalCode,
        public string $city,
        public bool $isDefault,
    ) {
    }

    /**
     * The addresses of the book, the default first, then the oldest first.
     *
     * @return list<self>
     */
    public static function listOf(AddressBook $book): array
    {
        $views = [];
        foreach ($book->addresses() as $saved) {
            $a = $saved->address;
            $views[] = new self($saved->id, $a->fullName, $a->phone, $a->street, $a->postalCode, $a->city, $saved->id === $book->defaultId());
        }
        usort($views, static fn (self $x, self $y): int => $y->isDefault <=> $x->isDefault);

        return $views;
    }
}
