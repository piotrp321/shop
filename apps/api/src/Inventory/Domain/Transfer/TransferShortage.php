<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\ExtendedProblem;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The source warehouse cannot give the units of every line (docs/features/stock-transfers/spec.md, T2): nothing is
 * dispatched. Lists every short line with what the source could give: its units, at most the available ones.
 */
final class TransferShortage extends \DomainException implements Conflict, ExtendedProblem, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/transfer-shortage';

    /**
     * @param non-empty-list<array{variantId: string, sku: string, requested: int, available: int}> $shortages
     */
    public function __construct(public readonly array $shortages)
    {
        parent::__construct(\sprintf('Za mało towaru w magazynie źródłowym (pozycje: %d). Nic nie zostało wydane.', \count($shortages)));
    }

    public function problemType(): string
    {
        return self::TYPE;
    }

    public function problemExtensions(): array
    {
        return ['shortages' => $this->shortages];
    }
}
