<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\GetSystemStatus;
use App\Backoffice\Application\Query\SystemSection;
use App\Shared\UI\Http\ProblemResponse;
use Doctrine\DBAL\Exception\ConnectionException;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class SystemStatusController
{
    use HandleTrait;

    /** Attribute of DashboardVoter (Infrastructure): the controller only knows its name. */
    private const string VIEW_SYSTEM_STATUS = 'VIEW_SYSTEM_STATUS';

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(env: 'default::SENTRY_RELEASE')] private readonly ?string $release,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/system', name: 'backoffice_system_status', methods: ['GET'])]
    #[IsGranted(self::VIEW_SYSTEM_STATUS)]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getSystemStatus',
        summary: 'System status',
        description: 'Services of the stack (each probe waits at most 1 s, concurrently), the queues of the broker and of the database, '
            .'and the revision of the build. Read-only; for administrators. A service that is down or a broker whose management API '
            .'does not answer (`queues` is null) does not fail the request.',
        tags: ['Staff'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The state of the system.',
                content: new OA\JsonContent(ref: new Model(type: SystemStatusResponse::class)),
            ),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member is not an administrator.'),
            new ProblemResponse(503, 'The database is unavailable, or the keys of the token issuer cannot be fetched (problem details without detail).'),
        ],
    )]
    public function __invoke(): JsonResponse
    {
        try {
            /** @var SystemSection $system */
            $system = $this->handle(new GetSystemStatus());
        } catch (ConnectionException $cause) {
            // A lost database connection is an outage, not a bug.
            throw new ServiceUnavailableHttpException(previous: $cause);
        }

        return new JsonResponse(SystemStatusResponse::of($system, '' === $this->release ? null : $this->release));
    }
}
