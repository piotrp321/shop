<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MeController
{
    #[Route('/api/v1/me', name: 'customer_me', methods: ['GET'])]
    #[Security(name: 'shop')]
    #[OA\Get(
        operationId: 'getMe',
        summary: 'Current customer',
        description: 'The customer identified by the access token of the `shop` realm.',
        tags: ['Customer'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The customer.',
                content: new OA\JsonContent(ref: new Model(type: MeResponse::class)),
            ),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    public function __invoke(#[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        $response = new JsonResponse(MeResponse::of($customer));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
