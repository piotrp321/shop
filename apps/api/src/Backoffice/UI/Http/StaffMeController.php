<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Profile\AvatarImages;
use App\Backoffice\Application\Profile\StaffProfiles;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class StaffMeController
{
    public function __construct(private StaffProfiles $profiles, private AvatarImages $avatars)
    {
    }

    #[Route('/api/v1/admin/me', name: 'backoffice_me', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getStaffMe',
        summary: 'Current staff member',
        description: 'The staff member identified by the access token of the `backoffice` realm, with any staff role, with the name and e-mail of the account and the own avatar.',
        tags: ['Staff'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The staff member.',
                content: new OA\JsonContent(ref: new Model(type: StaffMeResponse::class)),
            ),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    public function __invoke(#[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $key = $this->profiles->avatarKey($staffMember->id());

        return new JsonResponse(StaffMeResponse::of($staffMember, null === $key ? null : $this->avatars->view($key)));
    }
}
