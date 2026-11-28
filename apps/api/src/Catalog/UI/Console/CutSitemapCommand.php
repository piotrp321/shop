<?php

declare(strict_types=1);

namespace App\Catalog\UI\Console;

use App\Catalog\Application\Command\SitemapCutStatus;
use App\Catalog\Application\Command\SitemapCutter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'catalog:sitemap:cut', description: 'Cuts the sitemap chunks and publishes the boundaries the sitemap endpoints read (one cut at a time; without the lock it ends with code 0, cutting nothing).')]
final readonly class CutSitemapCommand
{
    public function __construct(private SitemapCutter $cutter)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $started = hrtime(true);
        $result = $this->cutter->cut();
        $seconds = (hrtime(true) - $started) / 1e9;

        if (SitemapCutStatus::LockHeld === $result->status) {
            $io->warning('Not cut: another cut is running (it publishes the boundaries when it ends).');

            return Command::SUCCESS;
        }

        $io->success(\sprintf('The sitemap was cut: %d boundaries, %d products, %.1f s.', $result->boundaries, $result->products, $seconds));

        return Command::SUCCESS;
    }
}
