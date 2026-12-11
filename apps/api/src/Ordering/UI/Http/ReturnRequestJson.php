<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\View\ReturnRequestView;

/**
 * The ReturnRequest schema of nelmio_api_doc.yaml (default area): a request as its customer sees it. Moments in
 * RFC 3339 and UTC.
 */
final class ReturnRequestJson
{
    /**
     * @return array<string, mixed>
     */
    public static function of(ReturnRequestView $request): array
    {
        return [
            'id' => $request->id,
            'number' => $request->number,
            'kind' => $request->kind,
            'reason' => $request->reason,
            'description' => $request->description,
            'lines' => self::lines($request->quantities),
            'status' => $request->status,
            'submittedAt' => self::utc($request->submittedAt),
            'decidedAt' => self::utc($request->decidedAt),
            'rejectionReason' => $request->rejectionReason,
        ];
    }

    /**
     * @param array<string, int> $quantities
     *
     * @return list<array{variantId: string, quantity: int}>
     */
    public static function lines(array $quantities): array
    {
        return array_map(static fn (string $variantId, int $quantity): array => ['variantId' => $variantId, 'quantity' => $quantity], array_keys($quantities), array_values($quantities));
    }

    /**
     * @return ($moment is null ? null : string)
     */
    public static function utc(?\DateTimeImmutable $moment): ?string
    {
        return $moment?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
