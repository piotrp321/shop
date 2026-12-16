<?php

declare(strict_types=1);

namespace App\DemoData\Reviews;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The texts of the generated reviews by rating (fixtures/demo-data/reviews.yaml): openings and details of each rating
 * 1 to 5, each a non-empty list of single lines.
 */
final readonly class ReviewTexts
{
    private const string FILE = 'reviews.yaml';

    public function __construct(
        #[Autowire('%kernel.project_dir%/fixtures/demo-data')]
        private string $directory,
    ) {
    }

    /**
     * @return array<int, array{openings: list<string>, details: list<string>}> by rating 1 to 5
     *
     * @throws \InvalidArgumentException a file that is not of this shape
     */
    public function byRating(): array
    {
        try {
            $data = Yaml::parseFile($this->directory.'/'.self::FILE);
        } catch (ParseException $e) {
            throw new \InvalidArgumentException(\sprintf('The dictionary "%s" is not valid YAML: %s', self::FILE, $e->getMessage()), 0, $e);
        }
        if (!\is_array($data)) {
            throw new \InvalidArgumentException(\sprintf('The dictionary "%s" has to be a map.', self::FILE));
        }
        $texts = [];
        for ($rating = 1; $rating <= 5; ++$rating) {
            $texts[$rating] = ['openings' => self::lines($data[$rating] ?? null, 'openings', $rating), 'details' => self::lines($data[$rating] ?? null, 'details', $rating)];
        }

        return $texts;
    }

    /**
     * @return list<string>
     */
    private static function lines(mixed $rating, string $key, int $value): array
    {
        $lines = \is_array($rating) ? ($rating[$key] ?? null) : null;
        if (!\is_array($lines) || [] === $lines || !array_is_list($lines)) {
            throw new \InvalidArgumentException(\sprintf('%s needs a non-empty list "%s" for the rating %d.', self::FILE, $key, $value));
        }
        $texts = [];
        foreach ($lines as $line) {
            if (!\is_string($line) || '' === trim($line) || 1 === preg_match('/[\x00-\x1F\x7F]/', $line)) {
                throw new \InvalidArgumentException(\sprintf('%s has an empty text or one with a control character in "%s" of the rating %d.', self::FILE, $key, $value));
            }
            $texts[] = $line;
        }

        return $texts;
    }
}
