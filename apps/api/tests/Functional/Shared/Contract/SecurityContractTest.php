<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Contract;

use App\Tests\Support\Contract\ApiContract;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Http\AccessMapInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The `security` of each operation of the documents is what Symfony requires (docs/features/api-contract/spec.md): an
 * operation `access_control` leaves to everyone (PUBLIC_ACCESS) without #[IsGranted] on its controller has
 * `security: []`; every other one requires the scheme of its document (`backoffice` under /api/v1/admin, `shop` under
 * the rest of /api/v1) and describes the 401 answer.
 */
final class SecurityContractTest extends KernelTestCase
{
    private const array SCHEMES = [ApiContract::STORE => 'shop', ApiContract::ADMIN => 'backoffice'];

    public function testTheSecurityOfEveryOperationIsWhatSymfonyRequires(): void
    {
        $mismatches = $this->mismatches([ApiContract::STORE => ApiContract::document(ApiContract::STORE), ApiContract::ADMIN => ApiContract::document(ApiContract::ADMIN)]);

        self::assertSame([], $mismatches, implode("\n", $mismatches));
    }

    public function testAPublicOperationTheCopyOfADocumentSecuresIsReported(): void
    {
        $store = ApiContract::document(ApiContract::STORE);
        $store['paths'] = ApiContract::map($store['paths'] ?? null);
        $item = ApiContract::map($store['paths']['/api/v1/payment-providers'] ?? null);
        $item['get'] = ['security' => [['shop' => []]]] + ApiContract::map($item['get'] ?? null);
        $store['paths']['/api/v1/payment-providers'] = $item;

        self::assertContains(
            'GET /api/v1/payment-providers: the document requires [{"shop":[]}], Symfony lets everyone in ([])',
            $this->mismatches([ApiContract::STORE => $store, ApiContract::ADMIN => ApiContract::document(ApiContract::ADMIN)]),
        );
    }

    public function testASecuredOperationTheCopyOfADocumentOpensIsReported(): void
    {
        $admin = ApiContract::document(ApiContract::ADMIN);
        $admin['paths'] = ApiContract::map($admin['paths'] ?? null);
        $item = ApiContract::map($admin['paths']['/api/v1/admin/orders'] ?? null);
        $item['get'] = ['security' => []] + ApiContract::map($item['get'] ?? null);
        $admin['paths']['/api/v1/admin/orders'] = $item;

        self::assertContains(
            'GET /api/v1/admin/orders: the document requires [], Symfony requires a token ([{"backoffice":[]}])',
            $this->mismatches([ApiContract::STORE => ApiContract::document(ApiContract::STORE), ApiContract::ADMIN => $admin]),
        );
    }

    /**
     * @param array<string, array<string, mixed>> $documents by name
     *
     * @return list<string>
     */
    private function mismatches(array $documents): array
    {
        $accessMap = self::getContainer()->get('security.access_map');
        self::assertInstanceOf(AccessMapInterface::class, $accessMap);
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        $mismatches = [];
        $checked = 0;
        foreach ($router->getRouteCollection()->all() as $route) {
            $name = ApiContract::documentOf($route->getPath());
            if (null === $name) {
                continue;
            }
            foreach ($route->getMethods() as $method) {
                $operation = ApiContract::map(ApiContract::map(ApiContract::map($documents[$name]['paths'] ?? null)[$route->getPath()] ?? null)[strtolower($method)] ?? null);
                if ([] === $operation) {
                    continue; // An operation missing from its document is reported by the contract check of the functional tests.
                }
                $url = (string) preg_replace('/\{[^}]+\}/', 'x', $route->getPath());
                [$attributes] = $accessMap->getPatterns(Request::create($url, $method));
                $public = [AuthenticatedVoter::PUBLIC_ACCESS] === $attributes && !self::isGranted($route->getDefault('_controller'));
                $required = $public ? [] : [[self::SCHEMES[$name] => []]];
                $documented = $operation['security'] ?? ApiContract::map($documents[$name]['security'] ?? null);
                $where = $method.' '.$route->getPath();
                if ($documented !== $required) {
                    $mismatches[] = \sprintf('%s: the document requires %s, Symfony %s (%s)', $where, json_encode($documented), $public ? 'lets everyone in' : 'requires a token', json_encode($required));
                }
                if (!$public && !\in_array('401', array_map(strval(...), array_keys(ApiContract::map($operation['responses'] ?? null))), true)) {
                    $mismatches[] = $where.': a secured operation without the 401 answer';
                }
                ++$checked;
            }
        }
        self::assertGreaterThanOrEqual(200, $checked);

        return $mismatches;
    }

    /**
     * Whether the controller or its method has #[IsGranted].
     */
    private static function isGranted(mixed $controller): bool
    {
        if (!\is_string($controller)) {
            return false;
        }
        [$class, $method] = explode('::', str_contains($controller, '::') ? $controller : $controller.'::__invoke', 2);
        if (!class_exists($class)) {
            return false;
        }

        return [] !== new \ReflectionClass($class)->getAttributes(IsGranted::class)
            || [] !== \ReflectionMethod::createFromMethodName($class.'::'.$method)->getAttributes(IsGranted::class);
    }
}
