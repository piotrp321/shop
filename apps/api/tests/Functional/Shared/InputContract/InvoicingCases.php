<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Invoicing\Application\Query\BackofficeInvoiceCursor;
use App\Invoicing\Application\Query\BackofficeInvoiceListItem;
use App\Invoicing\Application\Query\BackofficeInvoiceSort;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\UI\Http\Backoffice\InvoiceListQuery;
use Symfony\Component\Uid\Uuid;

/**
 * Rows of the input contract of the operations of Invoicing: the list of documents of the panel
 * (docs/features/invoicing/spec.md, F14).
 */
final class InvoicingCases
{
    private const string INVOICES = 'GET /api/v1/admin/invoices';

    /**
     * @return iterable<InputCase>
     */
    public static function all(): iterable
    {
        $staff = InputCase::STAFF;
        $none = InputContractFixtures::NONE;
        $cursor = BackofficeInvoiceCursor::after(self::listed(), BackofficeInvoiceSort::IssuedDescending)->encode();

        yield from ValidatorRows::perPage(self::INVOICES, $staff, $none, 100);
        yield from ValidatorRows::after(self::INVOICES, $staff, $none, $cursor);
        yield InputCase::query(self::INVOICES, $staff, $none, 'after', 'after=abc', 'after='.$cursor, 'after=abc', [['after', InvoiceListQuery::BAD_CURSOR]]);
        yield ValidatorRows::ofAnotherKind(self::INVOICES, $staff, $none, 'q', 'q=R-100001', InvoiceListQuery::BAD_TERM);
        yield ValidatorRows::ofAnotherKind(self::INVOICES, $staff, $none, 'kind', 'kind=correction', InvoiceListQuery::BAD_KIND);
        yield ValidatorRows::ofAnotherKind(self::INVOICES, $staff, $none, 'ksefStatus', 'ksefStatus=rejected', InvoiceListQuery::BAD_KSEF_STATUS);
        foreach (['issuedFrom', 'issuedTo'] as $day) {
            yield ValidatorRows::ofAnotherKind(self::INVOICES, $staff, $none, $day, $day.'=2026-01-15', InvoiceListQuery::BAD_DAY);
        }
        yield ValidatorRows::ofAnotherKind(self::INVOICES, $staff, $none, 'sort', 'sort=issuedAt', InvoiceListQuery::BAD_SORT);
        yield ValidatorRows::ofAnotherKind(self::INVOICES, $staff, $none, 'customerId', 'customerId=abc', InvoiceListQuery::BAD_CUSTOMER);
    }

    private static function listed(): BackofficeInvoiceListItem
    {
        return new BackofficeInvoiceListItem(Uuid::v4()->toRfc4122(), InvoiceKind::Vat, null, 'FV/1/12/2026', Uuid::v4()->toRfc4122(), 'R-100001', new \DateTimeImmutable(), 1_230, 'Anna Kowalska', null, false, KsefStatus::Queued);
    }
}
