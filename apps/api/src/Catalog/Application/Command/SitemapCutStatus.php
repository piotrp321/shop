<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

enum SitemapCutStatus
{
    /** The boundaries were cut and a new version was published. */
    case Published;
    /** Another process holds the lock: nothing was cut. */
    case LockHeld;
    /** The published version was cut at or after the request: nothing was cut. */
    case AlreadyCut;
}
