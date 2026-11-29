<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Response\Elasticsearch;

/**
 * Makes an index look as if another version of the code created it: the _meta of its mapping is replaced (Elasticsearch
 * replaces the whole _meta), the definition hash kept.
 */
final class IndexMeta
{
    /**
     * @param int|null $documentVersion null: no document_version, as in an index created before the field existed
     */
    public static function setDocumentVersion(Client $client, string $index, ?int $documentVersion): void
    {
        $mapping = $client->indices()->getMapping(['index' => $index]);
        \assert($mapping instanceof Elasticsearch);
        $ofIndex = $mapping->asArray()[$index] ?? null;
        $mappings = \is_array($ofIndex) ? ($ofIndex['mappings'] ?? null) : null;
        $meta = \is_array($mappings) ? ($mappings['_meta'] ?? null) : null;
        \assert(\is_array($meta) && \is_string($meta['definition_hash'] ?? null));
        $meta = ['definition_hash' => $meta['definition_hash']];
        if (null !== $documentVersion) {
            $meta['document_version'] = $documentVersion;
        }
        $client->indices()->putMapping(['index' => $index, 'body' => ['_meta' => $meta]]);
    }
}
