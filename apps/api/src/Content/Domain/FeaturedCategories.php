<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * The featured categories of the home page: an ordered list of category ids, written as a whole, the one list of the
 * store (it replaces the departments the code of the store used to hold). Without a stored list the version is 0 and
 * the list is empty; the first write makes it version 1.
 */
final class FeaturedCategories
{
    public const int MAX = 12;

    /**
     * @param list<string> $categoryIds
     */
    private function __construct(private array $categoryIds, private int $version)
    {
    }

    public static function none(): self
    {
        return new self([], 0);
    }

    /**
     * @param list<string> $categoryIds
     */
    public static function reconstitute(array $categoryIds, int $version): self
    {
        return new self($categoryIds, $version);
    }

    /**
     * @param list<string> $categoryIds category ids (UUIDs), each at most once, at most MAX
     *
     * @throws InvalidContent
     */
    public function replace(array $categoryIds): void
    {
        if (\count($categoryIds) > self::MAX) {
            throw new InvalidContent('categoryIds', \sprintf('Wyróżnionych kategorii może być najwyżej %d.', self::MAX));
        }
        $seen = [];
        foreach ($categoryIds as $id) {
            if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id)) {
                throw new InvalidContent('categoryIds', 'Identyfikator kategorii jest nieprawidłowy.');
            }
            if (isset($seen[$id])) {
                throw new InvalidContent('categoryIds', 'Kategoria może być wyróżniona tylko raz.');
            }
            $seen[$id] = true;
        }

        $this->categoryIds = $categoryIds;
        ++$this->version;
    }

    /**
     * @return list<string>
     */
    public function categoryIds(): array
    {
        return $this->categoryIds;
    }

    public function version(): int
    {
        return $this->version;
    }
}
