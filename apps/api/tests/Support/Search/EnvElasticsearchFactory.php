<?php

declare(strict_types=1);

namespace App\Tests\Support\Search;

use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;

/**
 * The factory of the clients of the tests that build their own: the address and the credentials of the Elasticsearch
 * of the stack come from the environment of the container, like the ones of the application.
 */
final class EnvElasticsearchFactory
{
    public static function create(bool $persistentConnections = false): ElasticsearchClientFactory
    {
        return new ElasticsearchClientFactory(
            self::variable('ELASTICSEARCH_URL'),
            1.0,
            $persistentConnections,
            self::variable('ELASTICSEARCH_USERNAME'),
            self::variable('ELASTICSEARCH_PASSWORD'),
        );
    }

    private static function variable(string $name): string
    {
        $value = $_SERVER[$name] ?? getenv($name);
        if (!\is_string($value) || '' === $value) {
            throw new \RuntimeException($name.' is not set.');
        }

        return $value;
    }
}
