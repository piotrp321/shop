<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Observability;

use App\Shared\Infrastructure\Observability\ProfiledRequestWithoutEnvironment;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\ProfilerListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class ProfiledRequestWithoutEnvironmentTest extends TestCase
{
    #[After]
    public function forgetTheVariables(): void
    {
        putenv('SHOP_TEST_PROCESS_SECRET');
        unset($_ENV['SHOP_TEST_DOTENV_SECRET']);
    }

    public function testNoVariableOfTheProcessOrOfDotenvIsLeftInTheServerParametersOfTheRequest(): void
    {
        putenv('SHOP_TEST_PROCESS_SECRET=process-value');
        $_ENV['SHOP_TEST_DOTENV_SECRET'] = 'dotenv-value';
        $request = Request::create('/api/v1/products?_profile=1', server: [
            'SHOP_TEST_PROCESS_SECRET' => 'process-value',
            'SHOP_TEST_DOTENV_SECRET' => 'dotenv-value',
            'HTTP_AUTHORIZATION' => 'Bearer token',
        ]);

        $this->respond($request, HttpKernelInterface::MAIN_REQUEST);

        self::assertFalse($request->server->has('SHOP_TEST_PROCESS_SECRET'));
        self::assertFalse($request->server->has('SHOP_TEST_DOTENV_SECRET'));
        // What describes the request itself stays for the profile.
        self::assertSame('Bearer token', $request->server->get('HTTP_AUTHORIZATION'));
        self::assertSame('/api/v1/products?_profile=1', $request->server->get('REQUEST_URI'));
        self::assertSame('GET', $request->server->get('REQUEST_METHOD'));
    }

    public function testASubRequestIsCleanedToo(): void
    {
        putenv('SHOP_TEST_PROCESS_SECRET=process-value');
        $request = Request::create('/fragment', server: ['SHOP_TEST_PROCESS_SECRET' => 'process-value']);

        $this->respond($request, HttpKernelInterface::SUB_REQUEST);

        self::assertFalse($request->server->has('SHOP_TEST_PROCESS_SECRET'));
    }

    public function testItRunsBeforeTheProfilerCollects(): void
    {
        $listener = (new \ReflectionClass(ProfiledRequestWithoutEnvironment::class))->getAttributes(AsEventListener::class)[0]->newInstance();
        $profiler = ProfilerListener::getSubscribedEvents()[KernelEvents::RESPONSE];

        self::assertSame(KernelEvents::RESPONSE, $listener->event);
        self::assertGreaterThan($profiler[1], $listener->priority);
    }

    private function respond(Request $request, int $type): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        (new ProfiledRequestWithoutEnvironment())(new ResponseEvent($kernel, $request, $type, new Response()));
    }
}
