<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\RouterInterface;

/**
 * A query string value the serializer does not take as an int ("1.5") is reported as a type error, but the serializer
 * still hands the raw string to an `int` constructor parameter, where PHP cuts it with a deprecation (#844). So a class
 * a controller of the router takes with #[MapQueryString] has no int, float or bool constructor parameter: such a field
 * is a property set after the constructor (ListProductsQuery::$perPage).
 */
final class QueryStringClassesTest extends KernelTestCase
{
    public function testNoQueryClassOfTheRouterTakesAScalarThroughItsConstructor(): void
    {
        $classes = $this->queryClasses();

        self::assertGreaterThanOrEqual(20, \count($classes));
        self::assertSame([], self::scalarParameters($classes));
    }

    public function testAQueryClassWithAnIntParameterBreaksTheRule(): void
    {
        $class = new class(1) {
            public function __construct(public readonly int $perPage)
            {
            }
        };

        self::assertSame([$class::class.'::$perPage is int'], self::scalarParameters([$class::class]));
    }

    /**
     * @param list<class-string> $classes
     *
     * @return list<string>
     */
    private static function scalarParameters(array $classes): array
    {
        $found = [];
        foreach ($classes as $class) {
            foreach (new \ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof \ReflectionNamedType && \in_array($type->getName(), ['int', 'float', 'bool'], true)) {
                    $found[] = \sprintf('%s::$%s is %s', $class, $parameter->getName(), $type);
                }
            }
        }

        return $found;
    }

    /**
     * @return list<class-string>
     */
    private function queryClasses(): array
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        $classes = [];
        foreach ($router->getRouteCollection()->all() as $route) {
            $controller = $route->getDefault('_controller');
            if (!\is_string($controller) || !str_starts_with($controller, 'App\\')) {
                continue;
            }
            [$class, $method] = explode('::', $controller, 2) + [1 => '__invoke'];
            if (!class_exists($class)) {
                continue;
            }
            foreach (new \ReflectionMethod($class, $method)->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ([] !== $parameter->getAttributes(MapQueryString::class) && $type instanceof \ReflectionNamedType && class_exists($type->getName())) {
                    $classes[$type->getName()] = true;
                }
            }
        }

        return array_keys($classes);
    }
}
