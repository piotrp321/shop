<?php

declare(strict_types=1);

namespace App\DemoData\Photo;

use League\Flysystem\FilesystemOperator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Step 2 of the generator with local photos (tests and CI): the files of fixtures/images are stored once in the bucket of the
 * product originals (Garage) under `originals/<sha256>.<extension>`. The products already point at these keys (PhotoKeys):
 * a file that would be stored under another key stops the step. A normal run takes its photos from the pool
 * (PhotoPoolLoader). Touches no table.
 */
final readonly class PhotoLoader
{
    public function __construct(
        private PhotoKeys $keys,
        #[Autowire(service: 'product_images.storage')]
        private FilesystemOperator $originals,
        #[Autowire('%kernel.project_dir%/fixtures/images')]
        private string $imagesDirectory,
    ) {
    }

    /**
     * @return array{files: int}
     */
    public function load(): array
    {
        $files = 0;
        foreach ($this->keys->ofFixtures() as $file => $expected) {
            $path = rtrim($this->imagesDirectory, '/').'/'.$file;
            $contents = file_get_contents($path);
            if (false === $contents) {
                throw new \RuntimeException(\sprintf('The photo "%s" could not be read.', $path));
            }
            $key = ImageKeys::verified($file, $contents, $expected);
            if (!$this->originals->fileExists($key)) {
                $this->originals->write($key, $contents);
            }
            ++$files;
        }

        return ['files' => $files];
    }
}
