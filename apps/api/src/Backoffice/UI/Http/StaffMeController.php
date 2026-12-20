<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Profile\AvatarImages;
use App\Backoffice\Application\Profile\StaffProfiles;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class StaffMeController
{
    public function __construct(private StaffProfiles $profiles, private AvatarImages $avatars)
    {
    }

    #[Route('/api/v1/admin/me', name: 'backoffice_me', methods: ['GET'])]
    public function __invoke(#[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $key = $this->profiles->avatarKey($staffMember->id());

        return new JsonResponse(StaffMeResponse::of($staffMember, null === $key ? null : $this->avatars->view($key)));
    }
}
