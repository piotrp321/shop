<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MeController
{
    #[Route('/api/v1/me', name: 'customer_me', methods: ['GET'])]
    public function __invoke(#[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        return new JsonResponse(MeResponse::of($customer));
    }
}
