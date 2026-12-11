<?php

declare(strict_types=1);

namespace App\DemoData\Photo;

use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Profile\RunContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The keys of the originals of every photo group, known before any file is stored: a run with local photos (tests and CI) computes them from
 * the files of fixtures/images, every other from the manifest of the photo pool (the sum and the extension of each name),
 * without the archive and without the credentials of the bucket. The products step gives the products these keys while it
 * writes them; demo-data:photos stores the files and refuses one that would be stored under another key.
 */
final readonly class PhotoKeys
{
    public function __construct(
        private Dictionaries $dictionaries,
        #[Autowire('%kernel.project_dir%/fixtures/demo-data/photos.yaml')]
        private string $manifestPath,
        #[Autowire('%kernel.project_dir%/fixtures/images')]
        private string $imagesDirectory,
    ) {
    }

    /**
     * @return array<string, non-empty-list<string>> the keys of the originals of every photo group, in the order of the group
     *
     * @throws \RuntimeException when a file or the manifest cannot be read or the manifest has no file for a group
     */
    public function byGroup(RunContext $context): array
    {
        if ($context->localPhotos) {
            $keysByFile = $this->ofFixtures();
            $groups = [];
            foreach ($this->dictionaries->photoGroupNames() as $group) {
                $groups[$group] = array_map(static fn (string $file): string => $keysByFile[$file], $this->dictionaries->photoFiles($group));
            }

            return $groups;
        }

        $groups = $this->dictionaries->photoGroupNames();
        $manifest = PhotoManifest::fromFile($this->manifestPath, $groups);
        $withoutFiles = $manifest->groupsWithoutFiles($groups);
        if ([] !== $withoutFiles) {
            throw InvalidPhotoManifest::because('no files in the manifest for the photo groups: '.implode(', ', $withoutFiles));
        }

        return $manifest->keysByGroup();
    }

    /**
     * @return array<string, string> the key of every file of fixtures/images that a photo group uses, by file name
     */
    public function ofFixtures(): array
    {
        $keys = [];
        foreach ($this->dictionaries->allPhotoFiles() as $file) {
            $path = rtrim($this->imagesDirectory, '/').'/'.$file;
            $sha256 = is_file($path) ? hash_file('sha256', $path) : false;
            if (false === $sha256) {
                throw new \RuntimeException(\sprintf('The photo "%s" could not be read.', $path));
            }
            $keys[$file] = ImageKeys::forFile($sha256, $file);
        }

        return $keys;
    }
}
