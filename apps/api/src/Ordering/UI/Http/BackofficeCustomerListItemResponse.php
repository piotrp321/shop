<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\BackofficeCustomerListItem;

final readonly class BackofficeCustomerListItemResponse
{
    public function __construct(
        public string $customerId,
        public string $email,
        public string $fullName,
        public string $phone,
        public int $orderCount,
        public int $paidGross,
        public string $currency,
        public string $firstOrderAt,
        public string $lastOrderAt,
    ) {
    }

    public static function of(BackofficeCustomerListItem $item): self
    {
        return new self($item->customerId, $item->email, $item->fullName, $item->phone, $item->orderCount, $item->paidGross, $item->currency, self::utc($item->firstOrderAt), self::utc($item->lastOrderAt));
    }

    public static function utc(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
