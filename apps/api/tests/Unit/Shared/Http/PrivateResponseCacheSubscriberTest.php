<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Http;

use App\Shared\Infrastructure\Http\Cache\PrivateResponseCacheSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class PrivateResponseCacheSubscriberTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function privateResponses(): iterable
    {
        yield 'no header' => ['/api/v1/me/cart', null];
        yield 'max-age without public' => ['/api/v1/admin/orders', 'max-age=60'];
        yield 'the root of the API' => ['/api/v1', null];
    }

    #[DataProvider('privateResponses')]
    public function testAResponseUnderTheApiThatIsNotPublicIsPrivateNoStore(string $path, ?string $cacheControl): void
    {
        $response = new Response();
        if (null !== $cacheControl) {
            $response->headers->set('Cache-Control', $cacheControl);
        }

        $this->dispatch($path, $response);

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function testAPublicResponseKeepsItsHeader(): void
    {
        $response = new Response();
        $response->headers->set('Cache-Control', 'public, max-age=60, s-maxage=3600');

        $this->dispatch('/api/v1/products/a-slug', $response);

        self::assertSame('max-age=60, public, s-maxage=3600', $response->headers->get('Cache-Control'));
    }

    public function testAPathOutsideTheApiAndASubRequestAreUntouched(): void
    {
        $outside = new Response();
        $outside->headers->set('Cache-Control', 'no-store');
        $sibling = new Response();
        $subRequest = new Response();

        $this->dispatch('/payment-simulator/demo-card/pay/x', $outside);
        $this->dispatch('/api/v1x', $sibling);
        $this->dispatch('/api/v1/me/cart', $subRequest, HttpKernelInterface::SUB_REQUEST);

        self::assertSame('no-store, private', $outside->headers->get('Cache-Control'));
        self::assertSame('no-cache, private', $sibling->headers->get('Cache-Control'));
        self::assertSame('no-cache, private', $subRequest->headers->get('Cache-Control'));
    }

    private function dispatch(string $path, Response $response, int $type = HttpKernelInterface::MAIN_REQUEST): void
    {
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create($path), $type, $response);
        new PrivateResponseCacheSubscriber()->onResponse($event);
    }
}
