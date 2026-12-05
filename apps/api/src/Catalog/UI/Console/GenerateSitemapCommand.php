<?php

declare(strict_types=1);

namespace App\Catalog\UI\Console;

use App\Catalog\Application\Sitemap\SitemapGenerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'catalog:sitemap:generate', description: 'Writes the sitemap files to the object storage (the index last) and drops them from the Varnish cache; a failure leaves the previous sitemap.')]
final readonly class GenerateSitemapCommand
{
    public function __construct(private SitemapGenerator $generator)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $started = hrtime(true);
        $result = $this->generator->generate();

        $io->success(\sprintf(
            'The sitemap was written: %d chunks, %d products, %d old chunk files deleted, %.1f s.',
            $result->chunks,
            $result->products,
            $result->deleted,
            (hrtime(true) - $started) / 1e9,
        ));

        return Command::SUCCESS;
    }
}
