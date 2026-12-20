<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Contract;

use App\Tests\Support\Contract\ApiContract;
use App\Tests\Support\Contract\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The limits the API checks on its input are the limits its OpenAPI document gives (docs/features/api-contract/spec.md):
 * for each class a controller of the router takes with #[MapQueryString] or #[MapRequestPayload] (#[RequiredKeysBody]),
 * every validated property is a parameter or a field of the operation, and its Range, Length, Count and Choice give
 * the minimum and maximum, the lengths, the numbers of items and the enum of its schema. A rule the schema cannot carry
 * (the rule of texts, a checksum) stays in the description; the successful requests of the functional tests catch the
 * other direction (a document stricter than the API).
 */
final class InputConstraintsContractTest extends KernelTestCase
{
    public function testTheLimitsOfEveryInputClassAreTheLimitsOfItsDocument(): void
    {
        $mismatches = $this->allMismatches([ApiContract::STORE => ApiContract::document(ApiContract::STORE), ApiContract::ADMIN => ApiContract::document(ApiContract::ADMIN)]);

        self::assertSame([], $mismatches, implode("\n", $mismatches));
    }

    public function testAPageSizeTheCopyOfADocumentAllowsAboveTheLimitOfTheApiIsReported(): void
    {
        $store = ApiContract::document(ApiContract::STORE);
        $parameters = ['paths', '/api/v1/products', 'get', 'parameters'];
        foreach (ApiContract::map(self::at($store, $parameters)) as $i => $parameter) {
            if ('perPage' === (ApiContract::map($parameter)['name'] ?? null)) {
                $store = self::with($store, [...$parameters, $i, 'schema', 'maximum'], 100);
            }
        }

        self::assertContains(
            'GET /api/v1/products (query App\\Catalog\\UI\\Http\\ListProductsQuery): perPage: maximum is 100 in the document, 48 in the API',
            $this->allMismatches([ApiContract::STORE => $store, ApiContract::ADMIN => ApiContract::document(ApiContract::ADMIN)]),
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param list<string>         $path
     */
    private static function at(array $node, array $path): mixed
    {
        foreach ($path as $key) {
            $node = ApiContract::map($node)[$key] ?? null;
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $node
     * @param list<string>         $path
     *
     * @return array<string, mixed> a copy of the node with the value at the path
     */
    private static function with(array $node, array $path, mixed $value): array
    {
        $key = array_shift($path);
        \assert(null !== $key);
        $node[$key] = [] === $path ? $value : self::with(ApiContract::map($node[$key] ?? null), $path, $value);

        return $node;
    }

    /**
     * @param array<string, array<string, mixed>> $documents by name
     *
     * @return list<string>
     */
    private function allMismatches(array $documents): array
    {
        $mismatches = [];
        $checked = 0;
        foreach ($this->inputs() as [$name, $method, $path, $in, $class]) {
            $document = $documents[$name];
            $schemas = 'query' === $in ? self::querySchemas($document, $path, $method) : self::bodySchemas($document, $path, $method);
            $mismatches = [...$mismatches, ...self::mismatches(\sprintf('%s %s (%s %s)', $method, $path, $in, $class), $schemas, $this->constraints($class))];
            ++$checked;
        }
        self::assertGreaterThanOrEqual(90, $checked);

        return $mismatches;
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<Constraint>, string}>
     */
    public static function drifts(): iterable
    {
        yield 'a maximum of the document above the one of the API' => [['type' => 'integer', 'minimum' => 1, 'maximum' => 100], [new Assert\Range(min: 1, max: 48)], 'perPage: maximum is 100 in the document, 48 in the API'];
        yield 'a maximum the document does not give' => [['type' => 'integer', 'minimum' => 1], [new Assert\Range(min: 1, max: 48)], 'perPage: maximum is none in the document, 48 in the API'];
        yield 'a lower minimum of a positive number' => [['type' => 'integer', 'minimum' => 0], [new Assert\Positive()], 'perPage: minimum is 0 in the document, 1 in the API'];
        yield 'an exclusive minimum one too high' => [['type' => 'integer', 'minimum' => 1, 'exclusiveMinimum' => true], [new Assert\Positive()], 'perPage: minimum is 2 in the document, 1 in the API'];
        yield 'a longer text' => [['type' => 'string', 'maxLength' => 200], [new Assert\Sequentially([new Assert\NotBlank(), new Assert\Length(max: 100)])], 'perPage: maxLength is 200 in the document, 100 in the API'];
        yield 'another enum' => [['type' => 'string', 'enum' => ['a', 'b']], [new Assert\Choice(choices: ['a'])], 'perPage: enum is a, b in the document, a in the API'];
        yield 'more items' => [['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string']], [new Assert\Count(max: 48)], 'perPage: maxItems is 50 in the document, 48 in the API'];
        yield 'a longer item' => [['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 61]], [new Assert\All([new Assert\Length(max: 60)])], 'perPage[]: maxLength is 61 in the document, 60 in the API'];
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<Constraint>     $constraints
     */
    #[DataProvider('drifts')]
    public function testADriftOfALimitIsReported(array $schema, array $constraints, string $mismatch): void
    {
        self::assertSame(['GET /x: '.$mismatch], self::mismatches('GET /x', ['perPage' => $schema], ['perPage' => $constraints]));
    }

    public function testTheSameLimitsPass(): void
    {
        self::assertSame([], self::mismatches('GET /x', ['perPage' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 48]], ['perPage' => [new Assert\Range(min: 1, max: 48)]]));
        self::assertSame([], self::mismatches('GET /x', ['version' => ['type' => 'integer', 'minimum' => 0, 'exclusiveMinimum' => true]], ['version' => [new Assert\Positive()]]));
    }

    public function testAValidatedPropertyTheDocumentDoesNotDescribeIsReported(): void
    {
        self::assertSame(['GET /x: perPage is not in the document'], self::mismatches('GET /x', [], ['perPage' => [new Assert\Positive()]]));
    }

    /**
     * @param array<string, array<string, mixed>> $schemas     the schema of each parameter or field
     * @param array<string, list<Constraint>>     $constraints the constraints of each property of the class
     *
     * @return list<string>
     */
    private static function mismatches(string $where, array $schemas, array $constraints): array
    {
        $found = [];
        foreach ($constraints as $property => $list) {
            if (!isset($schemas[$property])) {
                $found[] = \sprintf('%s: %s is not in the document', $where, $property);
                continue;
            }
            foreach (self::limits($list, $schemas[$property], $property) as [$name, $keyword, $documented, $checked]) {
                if ($documented !== $checked) {
                    $found[] = \sprintf('%s: %s: %s is %s in the document, %s in the API', $where, $name, $keyword, $documented ?? 'none', $checked);
                }
            }
        }

        return $found;
    }

    /**
     * @param list<Constraint>     $constraints
     * @param array<string, mixed> $schema
     *
     * @return list<array{string, string, ?string, string}> the name, the keyword, the value of the schema and the one of
     *                                                      the API, both as text
     */
    private static function limits(array $constraints, array $schema, string $name): array
    {
        $limits = [];
        $add = static function (string $keyword, mixed $checked) use (&$limits, $schema, $name): void {
            if (null !== $checked) {
                $limits[] = [$name, $keyword, self::documented($schema, $keyword), self::text($checked)];
            }
        };
        foreach (self::flatten($constraints) as $constraint) {
            if ($constraint instanceof Assert\All) {
                $limits = [...$limits, ...self::limits(self::constraintList($constraint->constraints), ApiContract::map($schema['items'] ?? null), $name.'[]')];
            } elseif ($constraint instanceof Assert\Range) {
                $add('minimum', $constraint->min);
                $add('maximum', $constraint->max);
            } elseif ($constraint instanceof Assert\Positive) {
                $add('minimum', 1);
            } elseif ($constraint instanceof Assert\PositiveOrZero) {
                $add('minimum', 0);
            } elseif ($constraint instanceof Assert\Length) {
                $add('minLength', $constraint->min > 1 ? $constraint->min : null);
                $add('maxLength', $constraint->max);
            } elseif ($constraint instanceof Assert\Count) {
                $add('minItems', $constraint->min > 1 ? $constraint->min : null);
                $add('maxItems', $constraint->max);
            } elseif ($constraint instanceof Assert\Choice && \is_array($constraint->choices)) {
                $add('enum', array_values(array_filter($constraint->choices, static fn (mixed $choice): bool => null !== $choice)));
            }
        }

        return $limits;
    }

    /**
     * @param list<Constraint> $constraints
     *
     * @return list<Constraint> the constraints with those of Sequentially and Compound in their place
     */
    private static function flatten(array $constraints): array
    {
        $flat = [];
        foreach ($constraints as $constraint) {
            if ($constraint instanceof Assert\Sequentially || $constraint instanceof Assert\Compound) {
                $flat = [...$flat, ...self::flatten(self::constraintList($constraint->constraints))];
            } else {
                $flat[] = $constraint;
            }
        }

        return $flat;
    }

    /**
     * The value of a keyword of the schema as text; an exclusive bound of an integer (OpenAPI 3.0 `exclusiveMinimum:
     * true`) as the inclusive one.
     *
     * @param array<string, mixed> $schema
     */
    private static function documented(array $schema, string $keyword): ?string
    {
        if (!isset($schema[$keyword])) {
            return null;
        }
        $value = $schema[$keyword];
        $exclusive = ['minimum' => 'exclusiveMinimum', 'maximum' => 'exclusiveMaximum'][$keyword] ?? null;
        if (null !== $exclusive && true === ($schema[$exclusive] ?? false)) {
            if ('integer' !== ($schema['type'] ?? null) || !is_numeric($value)) {
                return self::text($value).' (exclusive)';
            }
            $value = 'minimum' === $keyword ? (int) $value + 1 : (int) $value - 1;
        }

        return self::text($value);
    }

    /**
     * @return list<Constraint>
     */
    private static function constraintList(mixed $constraints): array
    {
        return array_values(array_filter(\is_array($constraints) ? $constraints : [$constraints], static fn (mixed $item): bool => $item instanceof Constraint));
    }

    private static function text(mixed $value): string
    {
        if (\is_array($value)) {
            return implode(', ', array_map(self::text(...), array_filter($value, static fn (mixed $item): bool => null !== $item)));
        }

        return match (true) {
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value), \is_float($value) => (string) (0.0 === fmod((float) $value, 1.0) ? (int) $value : $value),
            \is_string($value) => $value,
            default => get_debug_type($value),
        };
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, array<string, mixed>>
     */
    private static function querySchemas(array $document, string $path, string $method): array
    {
        $operation = ApiContract::map(ApiContract::map(ApiContract::map($document['paths'] ?? null)[$path] ?? null)[strtolower($method)] ?? null);
        $schemas = [];
        foreach (ApiContract::map($operation['parameters'] ?? null) as $parameter) {
            $parameter = ApiContract::map($parameter);
            if ('query' === ($parameter['in'] ?? null) && \is_string($parameter['name'] ?? null)) {
                $schemas[$parameter['name']] = Schema::resolve($document, $parameter['schema'] ?? null);
            }
        }

        return $schemas;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, array<string, mixed>>
     */
    private static function bodySchemas(array $document, string $path, string $method): array
    {
        $operation = ApiContract::map(ApiContract::map(ApiContract::map($document['paths'] ?? null)[$path] ?? null)[strtolower($method)] ?? null);
        $content = ApiContract::map(ApiContract::map($operation['requestBody'] ?? null)['content'] ?? null);

        return Schema::properties($document, ApiContract::map($content['application/json'] ?? null)['schema'] ?? null);
    }

    /**
     * @param class-string $class
     *
     * @return array<string, list<Constraint>> the constraints of each validated property
     */
    private function constraints(string $class): array
    {
        $validator = self::getContainer()->get(ValidatorInterface::class);
        self::assertInstanceOf(ValidatorInterface::class, $validator);
        $metadata = $validator->getMetadataFor($class);
        self::assertInstanceOf(ClassMetadataInterface::class, $metadata);

        $constraints = [];
        foreach ($metadata->getConstrainedProperties() as $property) {
            foreach ($metadata->getPropertyMetadata($property) as $member) {
                foreach ($member->getConstraints() as $constraint) {
                    $constraints[$property][] = $constraint;
                }
            }
        }

        return $constraints;
    }

    /**
     * Each input class of each route of the API with its document.
     *
     * @return list<array{string, string, string, 'query'|'body', class-string}> the document, the method, the path, where
     *                                                                           the class is read from and the class
     */
    private function inputs(): array
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        $inputs = [];
        foreach ($router->getRouteCollection()->all() as $route) {
            $document = ApiContract::documentOf($route->getPath());
            $controller = $route->getDefault('_controller');
            if (null === $document || !\is_string($controller)) {
                continue;
            }
            // An invokable controller is named by its class alone.
            $controller = str_contains($controller, '::') ? $controller : $controller.'::__invoke';
            foreach (\ReflectionMethod::createFromMethodName($controller)->getParameters() as $parameter) {
                $in = match (true) {
                    [] !== $parameter->getAttributes(MapQueryString::class) => 'query',
                    [] !== $parameter->getAttributes(MapRequestPayload::class, \ReflectionAttribute::IS_INSTANCEOF) => 'body',
                    default => null,
                };
                $type = $parameter->getType();
                if (null === $in || !$type instanceof \ReflectionNamedType || !class_exists($type->getName())) {
                    continue;
                }
                foreach ($route->getMethods() as $method) {
                    $inputs[] = [$document, $method, $route->getPath(), $in, $type->getName()];
                }
            }
        }

        return $inputs;
    }
}
