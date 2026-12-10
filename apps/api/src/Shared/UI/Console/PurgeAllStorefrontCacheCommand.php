<?php

declare(strict_types=1);

namespace App\Shared\UI\Console;

use App\Shared\Infrastructure\Http\Cache\StorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Purges the whole catalog in Varnish: the tag `catalog` (the reads of the API and the pages), or with --pages the tag
 * `pages` only (the HTML of the store after a deployment, the Job purge-caches; docs/features/frontend-cache/spec.md,
 * F13). `make seed` runs it last, after the seeds (whose events invalidate nothing). The purge gets up to ATTEMPTS
 * tries, $retryDelay seconds apart, for a Varnish that is still starting.
 *
 * Exit codes: 0 purged, 2 the last attempt still failed (e.g. Varnish is down).
 */
#[AsCommand(name: 'storefront:cache:purge-all', description: 'Purges the catalog (or with --pages only the store pages) in Varnish.')]
final readonly class PurgeAllStorefrontCacheCommand
{
    public const int ATTEMPTS = 5;
    public const int ERROR = 2;

    public function __construct(
        private StorefrontCache $cache,
        #[Autowire(param: 'app.storefront_cache.retry_delay')] private float $retryDelay,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('Purge only the store pages, not the reads of the API.')] bool $pages = false): int
    {
        $purge = $pages ? $this->cache->purgePages(...) : $this->cache->purgeAll(...);
        for ($attempt = 1;; ++$attempt) {
            try {
                $purge();
                break;
            } catch (StorefrontCacheFailure $failure) {
                if (self::ATTEMPTS === $attempt) {
                    $io->error('The storefront cache was not purged: '.$failure->getMessage());

                    return self::ERROR;
                }
                $io->warning(\sprintf('Attempt %d of %d of the Varnish purge failed (%s); retrying in %s s.', $attempt, self::ATTEMPTS, $failure->getMessage(), $this->retryDelay));
                usleep((int) ($this->retryDelay * 1_000_000));
            }
        }

        $io->success($pages ? 'The store pages were purged in Varnish.' : 'The catalog was purged in Varnish.');

        return Command::SUCCESS;
    }
}
