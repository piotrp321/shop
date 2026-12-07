<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * Releases the snapshot of the product index held by the cursor of a {@see ReadProductSnapshot} page. It never fails: a
 * failure is logged and the snapshot expires on its own. Answered with null.
 */
final readonly class ReleaseProductSnapshot
{
    /**
     * @param array<string, mixed> $cursor
     */
    public function __construct(public array $cursor)
    {
    }
}
