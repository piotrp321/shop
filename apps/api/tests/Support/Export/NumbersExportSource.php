<?php

declare(strict_types=1);

namespace App\Tests\Support\Export;

use App\Shared\Infrastructure\Export\ExportFilterNotFound;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSnapshotLost;
use App\Shared\Infrastructure\Export\ExportSource;

/**
 * An export source of the tests (registered by the autoconfiguration of tests/Support in the `test` environment): the
 * numbers 1..count as rows of exactly 30 bytes, so the tests can place the end of a part; a "snapshot" opened by the
 * first page and recorded when it is closed. The count 404 names nothing.
 *
 * @implements ExportSource<NumbersExportFilters>
 */
final class NumbersExportSource implements ExportSource
{
    public const string TYPE = 'test-numbers';
    public const string HEADER = 'n';

    /** @var list<array<string, mixed>> the cursors closed, in order */
    public static array $closed = [];
    /** @var list<int> the pages read, by their first number */
    public static array $pages = [];

    /** @var (\Closure(int): void)|null called with the first number of each page after it is read */
    public static ?\Closure $afterPage = null;

    public static function reset(): void
    {
        self::$closed = [];
        self::$pages = [];
        self::$afterPage = null;
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function attribute(): string
    {
        return 'ROLE_STAFF';
    }

    public function fileName(): string
    {
        return 'liczby';
    }

    public function header(): array
    {
        return [self::HEADER];
    }

    public function filtersClass(): string
    {
        return NumbersExportFilters::class;
    }

    public function check(object $filters): void
    {
        if ('404' === $filters->count) {
            throw new ExportFilterNotFound('Nie ma takiej liczby.');
        }
    }

    public function describe(object $filters): array
    {
        return ['Liczba wierszy: '.$filters->count];
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        $next = \is_int($cursor['next'] ?? null) ? $cursor['next'] : 1;
        $page = \is_int($cursor['page'] ?? null) ? $cursor['page'] : 0;
        if ('' !== $filters->loseSnapshotAfter && $page >= (int) $filters->loseSnapshotAfter) {
            throw new ExportSnapshotLost('The snapshot of the test source is gone.');
        }
        self::$pages[] = $next;
        $count = (int) $filters->count;
        $rows = [];
        for ($number = $next; $number <= $count && \count($rows) < $limit; ++$number) {
            // 28 digits and CRLF: 30 bytes.
            $rows[] = [str_pad((string) $number, 28, '0', \STR_PAD_LEFT)];
        }

        if (null !== self::$afterPage) {
            (self::$afterPage)($next);
        }

        return new ExportPage($rows, ['snapshot' => 'open', 'next' => $next + \count($rows), 'page' => $page + 1], \count($rows) < $limit);
    }

    public function close(array $cursor): void
    {
        self::$closed[] = $cursor;
    }
}
