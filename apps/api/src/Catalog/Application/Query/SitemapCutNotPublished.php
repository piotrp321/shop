<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * No version of the sitemap boundaries is published yet for the configured chunk size: the list of the chunks cannot
 * be answered until the cut (asked for) has run.
 */
final class SitemapCutNotPublished extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('No cut of the sitemap chunks is published yet.');
    }
}
