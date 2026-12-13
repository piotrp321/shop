<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\Clock;
use App\Pricing\Application\Port\DiscountCodeReader;
use App\Pricing\Application\Port\ListedDiscountCode;
use App\Pricing\Domain\DiscountCode\DiscountCodeStatus;
use App\Pricing\Domain\DiscountCode\ValidityPeriod;
use App\Shared\Domain\BoundedCount;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListDiscountCodesHandler
{
    /** The beginning of a code (DiscountCodeValue): its characters, at most as long as a code. */
    private const string PREFIX = '/^[A-Z0-9-]{1,32}$/D';

    public function __construct(
        private DiscountCodeReader $codes,
        private Clock $clock,
    ) {
    }

    /**
     * The status filter and the status of each item are taken at one moment. The prefix is compared like a code:
     * in upper case, the phrase as the rule of texts trimmed it (T2) and no further: a format character T2 leaves next
     * to a visible one is part of the prefix; one with a character no code has gives an empty page without a read. One code more
     * than the page is read: its presence is what tells there is a next page. The first page (no cursor) also
     * carries the bounded total of the filters: the number of its rows when there is no next page (nothing to
     * count), otherwise the reader counts.
     *
     * @throws InvalidDiscountCodeCursor
     */
    public function __invoke(ListDiscountCodes $query): DiscountCodeList
    {
        $after = null === $query->after ? null : DiscountCodeCursor::decode($query->after);
        $prefix = null === $query->q ? null : self::prefix($query->q);
        if (false === $prefix) {
            return new DiscountCodeList([], null, null === $after ? new BoundedCount(0, false) : null);
        }
        $now = $this->clock->now();

        $codes = $this->codes->page($query->status, $prefix, $now, $after, $query->perPage + 1);
        $next = null;
        if (\count($codes) > $query->perPage) {
            $codes = \array_slice($codes, 0, $query->perPage);
            $next = DiscountCodeCursor::after($codes[$query->perPage - 1])->encode();
            $total = null === $after ? $this->codes->count($query->status, $prefix, $now) : null;
        } else {
            $total = null === $after ? new BoundedCount(\count($codes), false) : null;
        }

        return new DiscountCodeList(array_map(static fn (ListedDiscountCode $code): DiscountCodeView => self::item($code, $now), $codes), $next, $total);
    }

    /**
     * The code as an item of the list, with its status at the moment.
     */
    public static function item(ListedDiscountCode $code, \DateTimeImmutable $now): DiscountCodeView
    {
        return new DiscountCodeView(
            $code->id,
            $code->code,
            $code->kind,
            $code->value,
            $code->minimumOrderGross,
            $code->startsAt,
            $code->endsAt,
            $code->usageLimit,
            $code->activeUses,
            $code->enabled,
            DiscountCodeStatus::of($code->enabled, ValidityPeriod::of($code->startsAt, $code->endsAt), $now),
            $code->version,
            $code->combinesWithCatalog,
            $code->combinesWithCart,
            $code->combinesWithFreeDelivery,
        );
    }

    /**
     * @param string $q the phrase after Text::normalize (the query of the controller); it is not trimmed again, by this
     *                  or any other rule
     *
     * @return string|false the prefix in the form of a stored code, false when no code can start with it
     */
    public static function prefix(string $q): string|false
    {
        if (!mb_check_encoding($q, 'UTF-8')) {
            return false;
        }
        $prefix = strtoupper($q);

        return 1 === preg_match(self::PREFIX, $prefix) ? $prefix : false;
    }
}
