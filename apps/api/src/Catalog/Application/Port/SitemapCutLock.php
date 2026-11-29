<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * One cut of the sitemap at a time, across processes (the command, the worker).
 */
interface SitemapCutLock
{
    /**
     * Runs the work in a transaction that holds the lock, so the lock is released by the end of that transaction, a commit or
     * a rollback, and by no other way: an error of the database inside the work cannot leave it behind on a connection that
     * lives on (the worker). The transaction joins the one of the caller (a savepoint), and the lock then lasts until that
     * one ends.
     *
     * @param \Closure(): void $work not run when another process holds the lock
     *
     * @return bool false when another process holds the lock (the work did not run)
     */
    public function runExclusively(\Closure $work): bool;
}
