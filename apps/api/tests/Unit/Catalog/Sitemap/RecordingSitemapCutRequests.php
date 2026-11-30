<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Port\SitemapCutRequests;

final class RecordingSitemapCutRequests implements SitemapCutRequests
{
    /** @var list<\DateTimeImmutable> */
    public array $requested = [];

    public function request(\DateTimeImmutable $requestedAt): void
    {
        $this->requested[] = $requestedAt;
    }
}
