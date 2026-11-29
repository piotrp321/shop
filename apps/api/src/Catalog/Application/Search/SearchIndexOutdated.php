<?php

declare(strict_types=1);

namespace App\Catalog\Application\Search;

/**
 * The alias points to an index built from an older definition than the one the application runs on: it lacks the fields
 * a query of the panel would ask for, and Elasticsearch would answer such a query, silently, with wrong results. Until the
 * index is rebuilt (`catalog:reindex`) the readers of the panel must not use it.
 */
final class SearchIndexOutdated extends \RuntimeException
{
}
