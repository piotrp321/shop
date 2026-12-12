<?php

declare(strict_types=1);

namespace App\Content\UI\Console;

use App\Content\Application\ContentImagesUnavailable;
use App\Content\Application\Demo\DemoContentSeeder;
use App\Content\Application\Port\ContentReset;
use App\Content\Application\Port\DemoContentSource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Removes the editable content (banners, sections, featured categories, pages) and creates the demo one of
 * fixtures/content.yaml, uploading its photos. The catalog is seeded first: the content names its categories.
 * Exit codes: 0 the content is in place, 1 the guard refused, the file is invalid or names a category that does not
 * exist (nothing was changed); a failure of the database or of the image storage ends the command with the exception.
 */
#[AsCommand(name: 'content:seed-demo', description: 'Removes the editable content of the store and creates the demo one.')]
final readonly class SeedDemoContentCommand
{
    public function __construct(
        private DemoContentSource $source,
        private DemoContentSeeder $seeder,
        private ContentReset $reset,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Allow the reset in prod, where it deletes the banners, sections, featured categories and pages')]
        bool $forceReset = false,
    ): int {
        if (\in_array($this->environment, ['prod', 'profiler'], true) && !$forceReset) {
            $io->error('The seed deletes the editable content of the store. In prod it needs --force-reset; nothing was changed.');

            return Command::FAILURE;
        }

        try {
            $content = $this->source->load();
            $categoryIds = $this->seeder->categoryIds($content);
            $photos = $this->seeder->storePhotos($content);
        } catch (\InvalidArgumentException|ContentImagesUnavailable $e) {
            $io->error($e->getMessage().' Nothing was changed.');

            return Command::FAILURE;
        }

        $this->reset->reset();
        $created = $this->seeder->seed($content, $categoryIds, $photos);

        $io->success(\sprintf('banners: %d, sections: %d, featured categories: %d, pages: %d', $created['banners'], $created['sections'], $created['featuredCategories'], $created['pages']));

        return Command::SUCCESS;
    }
}
