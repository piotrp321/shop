<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Demo;

use App\Content\Application\Command\InfoPageData;
use App\Content\Application\Demo\DemoBanner;
use App\Content\Application\Demo\DemoContent;
use App\Content\Application\Demo\DemoSection;
use App\Content\Application\Port\DemoContentSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The demo content from apps/api/fixtures/content.yaml, with the photos of apps/api/fixtures/images:
 *
 * - `banners`: a list of mappings `image` (a file of the photos), `alt`, `eyebrow` (optional), `title`, `text`
 *   (optional), `linkPath` and `linkLabel` (optional, together), `active` (default true) and, for a planned banner,
 *   `startsInDays` with `days` (the window of display from the seed); their order is their position;
 * - `sections`: a list of mappings `kind` (`new`, `promotions` or `category`), `title` and, for `category`, `category`
 *   (the slug path, e.g. `turystyka/biwak`), and `active` (default true); their order is their position;
 * - `featuredCategories`: a list of slug paths;
 * - `pages`: a mapping of the slug of each information page to `title`, `lead` and `sections` (a list of `heading` and
 *   `body`; blank lines separate the paragraphs of a body).
 */
final readonly class YamlDemoContentSource implements DemoContentSource
{
    private const array BANNER_KEYS = ['image', 'alt', 'eyebrow', 'title', 'text', 'linkPath', 'linkLabel', 'active', 'startsInDays', 'days'];
    private const array SECTION_KEYS = ['kind', 'title', 'category', 'active'];
    private const array PAGE_KEYS = ['title', 'lead', 'sections'];

    public function __construct(
        #[Autowire('%kernel.project_dir%/fixtures/content.yaml')]
        private string $path,
        #[Autowire('%kernel.project_dir%/fixtures/images')]
        private string $photoDirectory,
    ) {
    }

    public function load(): DemoContent
    {
        if (!is_file($this->path) || !is_readable($this->path)) {
            throw new \InvalidArgumentException(\sprintf('The demo content file "%s" does not exist or is not readable.', $this->path));
        }
        try {
            $definition = Yaml::parseFile($this->path);
        } catch (ParseException $e) {
            throw new \InvalidArgumentException(\sprintf('The demo content file is not valid YAML: %s', $e->getMessage()), 0, $e);
        }
        if (!\is_array($definition)) {
            throw new \InvalidArgumentException('The demo content file must be a mapping of banners, sections, featuredCategories and pages.');
        }
        $unknown = array_diff(array_keys($definition), ['banners', 'sections', 'featuredCategories', 'pages']);
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('The demo content file has an unknown key "%s".', implode('", "', array_map(strval(...), $unknown))));
        }

        $banners = [];
        $photoPaths = [];
        foreach (self::entries($definition, 'banners', self::BANNER_KEYS) as $entry) {
            $file = self::text($entry, 'image', 'banner');
            $photoPaths[$file] = $this->photo($file);
            $starts = self::optionalInt($entry, 'startsInDays', 'banner');
            $days = self::optionalInt($entry, 'days', 'banner');
            if ((null === $starts) !== (null === $days) || (null !== $days && $days < 1)) {
                throw new \InvalidArgumentException('A demo banner has startsInDays together with days (at least 1), or neither.');
            }
            $banners[] = new DemoBanner(
                $file,
                self::text($entry, 'alt', 'banner'),
                self::optionalText($entry, 'eyebrow', 'banner'),
                self::text($entry, 'title', 'banner'),
                self::optionalText($entry, 'text', 'banner'),
                self::optionalText($entry, 'linkPath', 'banner'),
                self::optionalText($entry, 'linkLabel', 'banner'),
                self::flag($entry, 'banner'),
                $starts,
                $days,
            );
        }

        $homeSections = [];
        foreach (self::entries($definition, 'sections', self::SECTION_KEYS) as $entry) {
            $homeSections[] = new DemoSection(self::text($entry, 'kind', 'section'), self::text($entry, 'title', 'section'), self::optionalText($entry, 'category', 'section'), self::flag($entry, 'section'));
        }

        $featured = [];
        foreach (self::list($definition, 'featuredCategories') as $path) {
            if (!\is_string($path)) {
                throw new \InvalidArgumentException('Every featured category of the demo content must be a slug path.');
            }
            $featured[] = $path;
        }

        $pages = [];
        $rawPages = $definition['pages'] ?? null;
        if (!\is_array($rawPages) || [] === $rawPages || array_is_list($rawPages)) {
            throw new \InvalidArgumentException('The demo content must have `pages`, a mapping of the slug of each information page.');
        }
        foreach ($rawPages as $slug => $page) {
            if (!\is_array($page) || [] !== array_diff(array_keys($page), self::PAGE_KEYS)) {
                throw new \InvalidArgumentException(\sprintf('The demo page "%s" must be a mapping of title, lead and sections.', $slug));
            }
            $sections = $page['sections'] ?? null;
            if (!\is_array($sections) || !array_is_list($sections)) {
                throw new \InvalidArgumentException(\sprintf('The sections of the demo page "%s" must be a list.', $slug));
            }
            $pageSections = [];
            foreach ($sections as $section) {
                if (!\is_array($section) || [] !== array_diff(array_keys($section), ['heading', 'body'])) {
                    throw new \InvalidArgumentException(\sprintf('A section of the demo page "%s" must be a mapping of heading and body.', $slug));
                }
                $pageSections[] = ['heading' => self::text($section, 'heading', 'page section'), 'body' => self::text($section, 'body', 'page section')];
            }
            $pages[(string) $slug] = new InfoPageData(self::text($page, 'title', 'page'), self::text($page, 'lead', 'page'), $pageSections);
        }

        return new DemoContent($banners, $homeSections, $featured, $pages, $photoPaths);
    }

    private function photo(string $file): string
    {
        if (1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $file)) {
            throw new \InvalidArgumentException(\sprintf('The photo name "%s" of the demo content is not a file name.', $file));
        }
        $path = $this->photoDirectory.'/'.$file;
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException(\sprintf('The demo photo "%s" does not exist or is not readable.', $file));
        }

        return $path;
    }

    /**
     * @param array<array-key, mixed> $definition
     * @param list<string>            $keys
     *
     * @return list<array<array-key, mixed>>
     */
    private static function entries(array $definition, string $name, array $keys): array
    {
        $entries = [];
        foreach (self::list($definition, $name) as $entry) {
            if (!\is_array($entry) || [] !== array_diff(array_keys($entry), $keys)) {
                throw new \InvalidArgumentException(\sprintf('Every entry of `%s` of the demo content must be a mapping of %s.', $name, implode(', ', $keys)));
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return list<mixed>
     */
    private static function list(array $definition, string $name): array
    {
        $list = $definition[$name] ?? [];
        if (!\is_array($list) || !array_is_list($list)) {
            throw new \InvalidArgumentException(\sprintf('`%s` of the demo content must be a list.', $name));
        }

        return $list;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function text(array $entry, string $key, string $what): string
    {
        $value = $entry[$key] ?? null;
        if (!\is_string($value)) {
            throw new \InvalidArgumentException(\sprintf('The %s of a demo %s must be a text.', $key, $what));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function flag(array $entry, string $what): bool
    {
        $value = $entry['active'] ?? true;
        if (!\is_bool($value)) {
            throw new \InvalidArgumentException(\sprintf('The active of a demo %s must be true or false.', $what));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function optionalInt(array $entry, string $key, string $what): ?int
    {
        $value = $entry[$key] ?? null;
        if (null !== $value && !\is_int($value)) {
            throw new \InvalidArgumentException(\sprintf('The %s of a demo %s must be an integer.', $key, $what));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function optionalText(array $entry, string $key, string $what): ?string
    {
        $value = $entry[$key] ?? null;
        if (null !== $value && !\is_string($value)) {
            throw new \InvalidArgumentException(\sprintf('The %s of a demo %s must be a text.', $key, $what));
        }

        return $value;
    }
}
