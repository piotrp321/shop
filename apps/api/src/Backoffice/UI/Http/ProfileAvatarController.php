<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Profile\AvatarImages;
use App\Backoffice\Application\Profile\InvalidAvatarUpload;
use App\Backoffice\Application\Profile\StaffProfiles;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'uploadStaffAvatar',
        summary: 'Set the own avatar',
        description: 'Stores one image as the avatar of the staff member of the token, replacing the earlier one; any staff member with a permission. One file in the `file` field of a `multipart/form-data` body: JPEG, PNG, WebP, AVIF or HEIC decided by the content, up to 10 MB and 50 megapixels. It is shown cropped to a square. The `detail` of a 422 is a Polish text for the staff member.',
        tags: ['Staff'],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(
            type: 'object',
            required: ['file'],
            properties: [new OA\Property(property: 'file', type: 'string', format: 'binary', description: 'The image file.')],
        ))),
        responses: [
            new OA\Response(response: 200, description: 'The avatar is set.', content: new OA\JsonContent(ref: new Model(type: AvatarResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The member has no permission and is no superadmin (problem details).'),
            new ProblemResponse(422, 'No file, a file too large, of an unsupported type, of unreadable dimensions or of too high a resolution (problem details with a Polish `detail`).'),
            new ProblemResponse(503, 'The image storage (Garage) is unavailable, or the keys of the token issuer cannot be fetched (problem details without detail). Nothing changed.'),
        ],
    )]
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
    #[Security(name: 'backoffice')]
    #[OA\Delete(
        operationId: 'removeStaffAvatar',
        summary: 'Bring back the default avatar',
        description: 'Removes the own avatar of the staff member of the token from the profile; the panel shows the default avatar again. Repeating it changes nothing. Any staff member with a permission.',
        tags: ['Staff'],
        responses: [
            new OA\Response(response: 204, description: 'The default avatar is back.'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The member has no permission and is no superadmin (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    public function remove(#[CurrentUser] AuthenticatedStaffMember $staffMember): Response
    {
        $this->profiles->setAvatar($staffMember->id(), null, $this->clock->now());

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
