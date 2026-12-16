<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Audit;

use App\Invoicing\Domain\Buyer;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resource of Invoicing (docs/features/audit-log/spec.md, "Zawartość wpisu (D4)"): an invoice, labelled with
 * its number. The buyer and the NIP are personal data of the customer, so an entry has only the marker of a change.
 */
final class InvoicingAudit
{
    public const array BUYER_FIELDS = ['buyerType', 'buyerName', 'buyerNip', 'buyerStreet', 'buyerPostalCode', 'buyerCity'];

    public static function invoice(): AuditResource
    {
        return new AuditResource('invoice', [...self::BUYER_FIELDS, 'ksefStatus'], ['buyerName', 'buyerNip', 'buyerStreet', 'buyerPostalCode', 'buyerCity']);
    }

    /**
     * The buyer fields that differ, on both sides.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    public static function buyerDifference(Buyer $before, Buyer $after): array
    {
        $old = self::buyer($before);
        $new = self::buyer($after);
        $changedBefore = [];
        $changedAfter = [];
        foreach ($old as $field => $value) {
            if ($value !== $new[$field]) {
                $changedBefore[$field] = $value;
                $changedAfter[$field] = $new[$field];
            }
        }

        return [$changedBefore, $changedAfter];
    }

    /**
     * @return array<string, mixed>
     */
    private static function buyer(Buyer $buyer): array
    {
        return [
            'buyerType' => $buyer->type,
            'buyerName' => $buyer->name,
            'buyerNip' => $buyer->nip,
            'buyerStreet' => $buyer->street,
            'buyerPostalCode' => $buyer->postalCode,
            'buyerCity' => $buyer->city,
        ];
    }
}
