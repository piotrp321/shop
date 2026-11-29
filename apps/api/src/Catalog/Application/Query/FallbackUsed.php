<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether the product list read of the current request came from the fallback (the database instead of the search index,
 * docs/features/admin-queries/spec.md, D14). The source marks it, SearchBackofficeProductsHandler clears it before a list
 * and reads it after, so the response can say `degraded`; the port of the source stays what it was. The mark belongs to one
 * request: it is also reset with the services, for a process that serves many.
 */
final class FallbackUsed implements ResetInterface
{
    private bool $marked = false;

    public function mark(): void
    {
        $this->marked = true;
    }

    public function isMarked(): bool
    {
        return $this->marked;
    }

    public function clear(): void
    {
        $this->marked = false;
    }

    public function reset(): void
    {
        $this->clear();
    }
}
