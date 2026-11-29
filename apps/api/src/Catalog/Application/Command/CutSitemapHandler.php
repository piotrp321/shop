<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CutSitemapHandler
{
    public function __construct(private SitemapCutter $cutter)
    {
    }

    public function __invoke(CutSitemap $message): void
    {
        $this->cutter->cut($message->requestedAt);
    }
}
