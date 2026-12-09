<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class HealthController
{
    /**
     * @param string|null $release the deployed revision (APP_RELEASE, the image tag in the cluster); the deployment
     *                             workflow waits until /health reports its commit
     */
    public function __construct(
        #[Autowire('%env(default::APP_RELEASE)%')]
        private readonly ?string $release = null,
    ) {
    }

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $response = new JsonResponse(['status' => 'ok', 'release' => $this->release ?? '']);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
