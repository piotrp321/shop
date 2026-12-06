<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering;

use PHPUnit\Framework\TestCase;

/**
 * No HTTP API sets, changes or shows the flag `demo` of an order (docs/features/privacy/spec.md, P5): no schema of
 * openapi.json or openapi-admin.json, of a request or of a response, has a property `demo`, and no operation takes a
 * parameter of that name. The walk is shown on a copy with the property added.
 */
final class DemoFlagOutsideTheApiContractTest extends TestCase
{
    private const array DOCUMENTS = ['openapi.json', 'openapi-admin.json'];

    public function testNoDocumentDescribesTheFlag(): void
    {
        foreach (self::DOCUMENTS as $file) {
            self::assertSame([], self::placesOfTheFlag(self::document($file)), $file);
        }
    }

    public function testThePropertyOrParameterAddedToACopyIsFound(): void
    {
        $document = array_replace_recursive(self::document('openapi.json'), [
            'components' => ['schemas' => ['Extra' => ['type' => 'object', 'properties' => ['demo' => ['type' => 'boolean']]]]],
            'paths' => ['/extra' => ['post' => ['parameters' => [['name' => 'demo', 'in' => 'query']]]]],
        ]);

        self::assertEqualsCanonicalizing(['components.schemas.Extra.properties', 'paths./extra.post.parameters.0'], self::placesOfTheFlag($document));
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $file): array
    {
        $document = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/'.$file), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        /** @var array<string, mixed> $document */
        return $document;
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<string> the paths of the properties and parameters named `demo`
     */
    private static function placesOfTheFlag(array $node, string $path = ''): array
    {
        $places = [];
        foreach ($node as $key => $value) {
            if (!\is_array($value)) {
                continue;
            }
            $here = '' === $path ? (string) $key : $path.'.'.$key;
            if ('properties' === $key && \array_key_exists('demo', $value)) {
                $places[] = $here;
            }
            if ('demo' === ($value['name'] ?? null) && \array_key_exists('in', $value)) {
                $places[] = $here;
            }
            $places = [...$places, ...self::placesOfTheFlag($value, $here)];
        }

        return $places;
    }
}
