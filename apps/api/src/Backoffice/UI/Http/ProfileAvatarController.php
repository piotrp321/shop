<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Profile\AvatarImages;
use App\Backoffice\Application\Profile\InvalidAvatarUpload;
use App\Backoffice\Application\Profile\StaffProfiles;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The own avatar of the staff member of the token: never another member's, since neither a member id nor a key comes
 * from the request (the key follows the stored content).
 */
final readonly class ProfileAvatarController
{
    public function __construct(
        private StaffProfiles $profiles,
        private AvatarImages $avatars,
        private ClockInterface $clock,
        #[Autowire('%app.avatar_upload.max_bytes%')] private int $maxBytes,
    ) {
    }

    #[Route('/api/v1/admin/profile/avatar', name: 'backoffice_upload_avatar', methods: ['POST'])]
    public function upload(Request $request, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        // PHP drops the whole body of a request above post_max_size, so the file would be missing: the header tells why.
        $length = $request->headers->get('Content-Length');
        $limit = ini_parse_quantity((string) \ini_get('post_max_size'));
        if ($limit > 0 && null !== $length && ctype_digit($length) && (int) $length > $limit) {
            throw InvalidAvatarUpload::tooLarge($this->maxBytes);
        }
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            throw InvalidAvatarUpload::missingFile();
        }
        if (!$file->isValid()) {
            throw \UPLOAD_ERR_INI_SIZE === $file->getError() || \UPLOAD_ERR_FORM_SIZE === $file->getError() ? InvalidAvatarUpload::tooLarge($this->maxBytes) : InvalidAvatarUpload::notReceived();
        }
        if ($file->getSize() > $this->maxBytes) {
            throw InvalidAvatarUpload::tooLarge($this->maxBytes);
        }
        $contents = file_get_contents($file->getPathname());
        if (false === $contents) {
            throw InvalidAvatarUpload::notReceived();
        }

        $key = $this->avatars->store($contents);
        $this->profiles->setAvatar($staffMember->id(), $key, $this->clock->now());

        return new JsonResponse(AvatarResponse::of($this->avatars->view($key)));
    }

    #[Route('/api/v1/admin/profile/avatar', name: 'backoffice_remove_avatar', methods: ['DELETE'])]
    public function remove(#[CurrentUser] AuthenticatedStaffMember $staffMember): Response
    {
        $this->profiles->setAvatar($staffMember->id(), null, $this->clock->now());

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
