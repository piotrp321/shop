<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Backoffice\Application\Export\ExportListCursor;
use Symfony\Component\Uid\Uuid;

/**
 * Rows of the input contract of the operations of Backoffice.
 */
final class BackofficeCases
{
    private const string EXPORTS = 'GET /api/v1/admin/exports';
    private const string IMPORTS = 'GET /api/v1/admin/imports';
    private const string BAD_AUTHOR = 'Autor może mieć tylko wartość mine albo all.';

    /**
     * @return iterable<InputCase>
     */
    public static function all(): iterable
    {
        $staff = InputCase::STAFF;
        $none = InputContractFixtures::NONE;
        $cursor = new ExportListCursor(new \DateTimeImmutable(), Uuid::v7()->toRfc4122())->encode();
        // The lists of the export and the import jobs read the same query.
        foreach ([self::EXPORTS, self::IMPORTS] as $list) {
            yield from ValidatorRows::perPage($list, $staff, $none, 100);
            yield from ValidatorRows::after($list, $staff, $none, $cursor);
            yield InputCase::query($list, $staff, $none, 'after', 'after=abc', 'after='.$cursor, 'after=abc', [['after', 'Kursor stronicowania jest nieprawidłowy.']]);
            yield ValidatorRows::ofAnotherKind($list, $staff, $none, 'author', 'author=mine', self::BAD_AUTHOR);
            yield InputCase::query($list, $staff, $none, 'author', 'author=everyone', 'author=mine', 'author=everyone', [['author', self::BAD_AUTHOR]]);
        }
    }
}
