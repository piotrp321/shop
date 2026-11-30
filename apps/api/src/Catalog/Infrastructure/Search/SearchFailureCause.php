<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchIndexOutdated;
use App\Shared\Infrastructure\Concurrency\NoFreeSlot;

/**
 * The cause of a failed question to the search index, for the event `search_unavailable` (docs/features/overload-protection/spec.md,
 * R2 and R5; docs/features/admin-queries/spec.md, D14): `no_slot` when no search place of the pod was free (also as the
 * `previous` of the failure), otherwise read from the failure and its message, which {@see ElasticsearchErrorClassifier}
 * writes.
 */
final class SearchFailureCause
{
    private function __construct()
    {
    }

    /**
     * @return 'no_slot'|'timeout'|'rejected'|'unavailable'|'connection'|'outdated_index'|'error'
     */
    public static function of(\Throwable $failure): string
    {
        if ($failure instanceof NoFreeSlot || $failure->getPrevious() instanceof NoFreeSlot) {
            return 'no_slot';
        }
        if ($failure instanceof SearchIndexOutdated) {
            return 'outdated_index';
        }
        if ($failure instanceof SearchIndexError) {
            return 'error';
        }

        $message = $failure->getMessage();

        return match (true) {
            str_contains($message, 'rejected_execution') || str_contains($message, ': 429 ') => 'rejected',
            1 === preg_match('/: 50[234] /', $message) => 'unavailable',
            1 === preg_match('/time(d)?[ -]?out/i', $message) => 'timeout',
            default => 'connection',
        };
    }
}
