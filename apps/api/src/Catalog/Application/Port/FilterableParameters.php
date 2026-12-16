<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The global list of the names of filterable parameters (docs/features/es-index/spec.md, D3): a parameter of a product
 * whose name is on it gets a token of `attrs` in the search index. Its management in the panel comes with #1213; until
 * then only the seed fills it. A change of the list changes the documents of the products with the parameter, which
 * takes their reindexing.
 */
interface FilterableParameters
{
    /**
     * Adds the names that are not on the list yet; a name on the list without regard to case keeps its written form.
     *
     * @param list<string> $names
     */
    public function add(array $names): void;

    /**
     * The names in the order of their comparison keys.
     *
     * @return list<string>
     */
    public function all(): array;

    /**
     * Locks the list until the end of the caller's transaction, so concurrent changes of the panel go one after another
     * and see each other's names.
     *
     * @throws \LogicException outside a transaction
     */
    public function lock(): void;

    /**
     * Adds the name unless a name with its comparison key is there.
     *
     * @return bool whether it was added
     */
    public function insert(string $name): bool;

    /**
     * Removes the name with the comparison key of $name.
     *
     * @return bool whether there was one
     */
    public function remove(string $name): bool;
}
