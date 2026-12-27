<?php

declare(strict_types=1);

namespace App\Catalog\Application\Search;

/**
 * Outcome of switching the alias to a new index, read back from Elasticsearch.
 */
enum ActivationResult
{
    /** The alias points exactly to the new index. */
    case Activated;
    /** The alias stays where it was: the switch was refused or never sent. */
    case NotActivated;
    /**
     * The alias could not be read, points elsewhere, or still points to the previous index although nothing refused the
     * switch, so it may move yet; nothing may be deleted.
     */
    case Unknown;
}
