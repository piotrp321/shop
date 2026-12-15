<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\AccessChange;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A page of the history of access, newest first.')]
final readonly class AccessHistoryResponse
{
    /**
     * @param list<AccessChangeResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: AccessChangeResponse::class)))]
        public array $items,
        #[OA\Property(description: 'The cursor `before` of the next page; null on the last one.', nullable: true, format: 'uuid')]
        public ?string $nextCursor,
    ) {
    }

    /**
     * @param list<AccessChange> $changes one more than the page, to know whether a next one exists
     */
    public static function of(array $changes, int $limit): self
    {
        $page = \array_slice($changes, 0, $limit);

        return new self(
            array_map(AccessChangeResponse::of(...), $page),
            \count($changes) > $limit && [] !== $page ? $page[\count($page) - 1]->id : null,
        );
    }
}
