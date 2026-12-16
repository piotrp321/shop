<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Infrastructure\Audit;

use App\Backoffice\Infrastructure\Audit\AuditContext;
use App\Backoffice\Infrastructure\Audit\AuditRequestSubscriber;
use App\Shared\Application\Audit\AuditActor;
use App\Shared\Infrastructure\Http\ClientIp;
use App\Tests\Unit\Ordering\SpyLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The check of the coverage (docs/features/audit-log/spec.md, "Jeden mechanizm"): a successful write of the panel
 * without an entry fails outside `prod` and is an error log in `prod`; an entry, a confirmed no-change, a route of the
 * list UNAUDITED, a failed write and a read pass.
 */
final class AuditRequestSubscriberTest extends TestCase
{
    public function testAWriteWithoutAnEntryFailsOutsideProd(): void
    {
        $this->expectException(\LogicException::class);
        $this->respond('test', 'POST', 'backoffice_create_role', 201, 0);
    }

    public function testAWriteWithoutAnEntryIsAnErrorLogInProd(): void
    {
        $logger = $this->respond('prod', 'POST', 'backoffice_create_role', 201, 0);

        self::assertSame([['error', 'audit_entry_missing', ['route' => 'backoffice_create_role']]], $logger->records);
    }

    /**
     * @return iterable<string, array{string, string, int, int}>
     */
    public static function passing(): iterable
    {
        yield 'an entry' => ['POST', 'backoffice_create_role', 201, 1];
        yield 'a route without an entry' => ['POST', 'backoffice_upload_avatar', 201, 0];
        yield 'a failed write' => ['POST', 'backoffice_create_role', 409, 0];
        yield 'a read' => ['GET', 'backoffice_list_roles', 200, 0];
    }

    #[DataProvider('passing')]
    public function testPasses(string $method, string $route, int $status, int $entries): void
    {
        self::assertSame([], $this->respond('test', $method, $route, $status, $entries)->records);
    }

    private function respond(string $environment, string $method, string $route, int $status, int $entries): SpyLogger
    {
        $context = new AuditContext();
        $context->start(AuditActor::staff('staff-1', 'Anna'), null, $route, null);
        for ($i = 0; $i < $entries; ++$i) {
            $context->recorded();
        }
        $logger = new SpyLogger();
        $subscriber = new AuditRequestSubscriber($context, $this->createStub(Security::class), new ClientIp(null), $logger, $environment);
        $request = Request::create('/api/v1/admin/roles', $method);
        $request->attributes->set('_route', $route);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', $status)));

        return $logger;
    }
}
