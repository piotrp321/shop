<?php

declare(strict_types=1);

namespace App\Tests\Support\Contract;

/**
 * Reading of the schemas of a decoded OpenAPI document for the contract guards: references resolved, `allOf` merged,
 * the `null` alternative of a nullable schema (`anyOf: [schema, {enum: [null]}]`) dropped.
 */
final class Schema
{
    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed> the schema with its reference and the null alternative resolved
     */
    public static function resolve(array $document, mixed $schema): array
    {
        $schema = ApiContract::map($schema);
        for ($depth = 0; isset($schema['$ref']) && \is_string($schema['$ref']) && $depth < 20; ++$depth) {
            $schema = self::referenced($document, $schema['$ref']);
        }
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $members = array_values(array_filter(
                ApiContract::map($schema[$keyword] ?? null),
                static fn (mixed $member): bool => [null] !== (ApiContract::map($member)['enum'] ?? null),
            ));
            if (isset($schema[$keyword]) && 1 === \count($members)) {
                return self::resolve($document, $members[0]);
            }
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, array<string, mixed>> the properties of an object schema, those of every `allOf` member
     *                                             included, each resolved
     */
    public static function properties(array $document, mixed $schema): array
    {
        $schema = self::resolve($document, $schema);
        $properties = [];
        foreach (ApiContract::map($schema['allOf'] ?? null) as $member) {
            $properties += self::properties($document, $member);
        }
        foreach (ApiContract::map($schema['properties'] ?? null) as $name => $property) {
            $properties[$name] = self::resolve($document, $property);
        }

        return $properties;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    public static function referenced(array $document, string $reference): array
    {
        $node = $document;
        foreach (\array_slice(explode('/', $reference), 1) as $segment) {
            $node = ApiContract::map($node[str_replace(['~1', '~0'], ['/', '~'], $segment)] ?? null);
        }

        return $node;
    }
}
