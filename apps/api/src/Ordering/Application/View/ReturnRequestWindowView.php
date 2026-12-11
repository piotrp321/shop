<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestWindow;

/**
 * Until when a customer may submit each kind of request (the last day, in Europe/Warsaw) and the kinds open now.
 */
final readonly class ReturnRequestWindowView
{
    /**
     * @param list<string> $kinds
     */
    public function __construct(
        public string $withdrawalUntil,
        public string $complaintUntil,
        public array $kinds,
    ) {
    }

    public static function of(ReturnRequestWindow $window, \DateTimeImmutable $now): self
    {
        return new self(
            $window->withdrawalUntil->format('Y-m-d'),
            $window->complaintUntil->format('Y-m-d'),
            array_map(static fn (ReturnRequestKind $kind): string => $kind->value, $window->kinds($now)),
        );
    }
}
