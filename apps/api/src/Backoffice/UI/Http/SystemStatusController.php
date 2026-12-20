<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\GetSystemStatus;
use App\Backoffice\Application\Query\SystemSection;
use App\Backoffice\Application\Security\PermissionCatalog;
use Doctrine\DBAL\Exception\ConnectionException;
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

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(env: 'default::SENTRY_RELEASE')] private readonly ?string $release,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/system', name: 'backoffice_system_status', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::SYSTEM_STATUS_VIEW)]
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
