<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Contract;

use App\Tests\Support\Contract\ApiContract;
use PHPUnit\Framework\TestCase;

/**
 * Every object of an answer of the documents is closed (docs/features/api-contract/spec.md): a schema with `properties`
 * has `additionalProperties: false`, so the contract check of the functional tests catches a field the API sends and the
 * document does not describe. A member of an `allOf` of several members stays open (OpenAPI 3.0 closes each member on
 * its own: a closed member would refuse the fields of the others), and so does a component that is such a member
 * anywhere in the document, wherever else it is used; a map (`additionalProperties` with a schema) has
 * no fixed fields; the schemas of EXCEPTIONS are open for the reason given.
 */
final class ClosedResponseSchemasTest extends TestCase
{
    /**
     * Component schemas open on purpose, with the reason.
     */
    private const array EXCEPTIONS = [
        // RFC 9457: a problem type may add its own members, and clients ignore those they do not know.
        '#/components/schemas/Problem' => 'RFC 9457 extension members',
    ];

    public function testEveryObjectOfAnAnswerIsClosed(): void
    {
        $open = [...self::openObjects(ApiContract::document(ApiContract::STORE)), ...self::openObjects(ApiContract::document(ApiContract::ADMIN))];

        self::assertSame([], $open, implode("\n", $open));
    }

    public function testAnObjectTheCopyOfADocumentOpensIsReported(): void
    {
        $store = ApiContract::document(ApiContract::STORE);
        $schemas = ApiContract::map(ApiContract::map($store['components'] ?? null)['schemas'] ?? null);
        $provider = ApiContract::map($schemas['PaymentProvider'] ?? null);
        self::assertFalse($provider['additionalProperties'] ?? null);
        unset($provider['additionalProperties']);
        $schemas['PaymentProvider'] = $provider;
        $store['components'] = ['schemas' => $schemas] + ApiContract::map($store['components'] ?? null);

        self::assertContains('Shop API #/components/schemas/PaymentProvider', self::openObjects($store));
    }

    public function testAMemberOfAnAllOfAndAMapStayOpen(): void
    {
        $document = ['info' => ['title' => 'T'], 'paths' => ['/x' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => ['schema' => [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'extended' => ['allOf' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string']]], ['type' => 'object', 'properties' => ['b' => ['type' => 'string']]]]],
                'map' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                'open' => ['type' => 'object', 'properties' => ['c' => ['type' => 'string']]],
            ],
        ]]]]]]]]];

        self::assertSame(['T /paths/~1x/get/responses/200/content/application~1json/schema/properties/open'], self::openObjects($document));
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string> the title of the document and the place of each open object of its answers
     */
    private static function openObjects(array $document): array
    {
        $open = [];
        $visited = [];
        $members = [];
        self::collectMembers($document, $members);
        foreach (ApiContract::map($document['paths'] ?? null) as $path => $item) {
            foreach (ApiContract::map($item) as $method => $operation) {
                foreach (ApiContract::map(ApiContract::map($operation)['responses'] ?? null) as $status => $response) {
                    foreach (ApiContract::map(ApiContract::map($response)['content'] ?? null) as $type => $content) {
                        $place = '/paths/'.self::escape((string) $path).'/'.$method.'/responses/'.$status.'/content/'.self::escape((string) $type).'/schema';
                        self::walk($document, ApiContract::map($content)['schema'] ?? null, $place, false, $members, $visited, $open);
                    }
                }
            }
        }
        $title = ApiContract::map($document['info'] ?? null)['title'] ?? '';
        \assert(\is_string($title));

        return array_map(static fn (string $place): string => $title.' '.$place, $open);
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, true>  $members  the references that are a member of an allOf of several members
     * @param array<string, true>  $visited  the references already walked
     * @param list<string>         $open
     */
    private static function walk(array $document, mixed $schema, string $place, bool $inAllOf, array $members, array &$visited, array &$open): void
    {
        $schema = ApiContract::map($schema);
        if (isset($schema['$ref']) && \is_string($schema['$ref'])) {
            $reference = $schema['$ref'];
            // A component referenced from a member of an allOf of several members is checked there as a member.
            if (isset(self::EXCEPTIONS[$reference])) {
                return;
            }
            // A member of an allOf somewhere is open everywhere.
            $inAllOf = $inAllOf || isset($members[$reference]);
            $key = $reference.($inAllOf ? '#member' : '');
            if (isset($visited[$key])) {
                return;
            }
            $visited[$key] = true;
            $node = $document;
            foreach (\array_slice(explode('/', $reference), 1) as $segment) {
                $node = ApiContract::map($node[str_replace(['~1', '~0'], ['/', '~'], $segment)] ?? null);
            }
            self::walk($document, $node, $reference, $inAllOf, $members, $visited, $open);

            return;
        }

        if (isset($schema['properties']) && !$inAllOf && false !== ($schema['additionalProperties'] ?? null)) {
            $open[] = $place;
        }
        foreach (ApiContract::map($schema['properties'] ?? null) as $name => $property) {
            self::walk($document, $property, $place.'/properties/'.self::escape((string) $name), false, $members, $visited, $open);
        }
        foreach (['items', 'additionalProperties', 'not'] as $keyword) {
            if (\is_array($schema[$keyword] ?? null)) {
                self::walk($document, $schema[$keyword], $place.'/'.$keyword, false, $members, $visited, $open);
            }
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            $list = ApiContract::map($schema[$keyword] ?? null);
            foreach ($list as $i => $member) {
                self::walk($document, $member, $place.'/'.$keyword.'/'.$i, 'allOf' === $keyword && \count($list) > 1, $members, $visited, $open);
            }
        }
    }

    /**
     * @param array<string, true> $members the references that are a member of an allOf of several members
     */
    private static function collectMembers(mixed $node, array &$members): void
    {
        if (!\is_array($node)) {
            return;
        }
        $allOf = $node['allOf'] ?? null;
        if (\is_array($allOf) && \count($allOf) > 1) {
            foreach ($allOf as $member) {
                $reference = ApiContract::map($member)['$ref'] ?? null;
                if (\is_string($reference)) {
                    $members[$reference] = true;
                }
            }
        }
        foreach ($node as $child) {
            self::collectMembers($child, $members);
        }
    }

    private static function escape(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }
}
