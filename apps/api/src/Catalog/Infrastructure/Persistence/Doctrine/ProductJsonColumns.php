<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

/**
 * The jsonb columns of the product and its variants as DBAL reads them (a JSON text): the parameters, the axes and the
 * option values.
 */
final class ProductJsonColumns
{
    /**
     * @return list<array{name: string, value: string}>
     */
    public static function parameters(mixed $json): array
    {
        \assert(\is_string($json));
        $parameters = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($parameters) && array_is_list($parameters));

        /** @var list<array{name: string, value: string}> $parameters */
        return array_map(static fn (array $parameter): array => ['name' => $parameter['name'], 'value' => $parameter['value']], $parameters);
    }

    /**
     * @return list<string>
     */
    public static function strings(mixed $json): array
    {
        \assert(\is_string($json));
        $values = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($values) && array_is_list($values));

        /** @var list<string> $values */
        return $values;
    }
}
