<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Content\Application\Command\CreateHomeSection;
use App\Content\Application\Command\DeleteHomeSection;
use App\Content\Application\Command\HomeSectionData;
use App\Content\Application\Command\ReviseHomeSection;
use App\Content\Application\Query\GetHomeSection;
use App\Content\Application\Query\HomeSectionView;
use App\Content\Application\Query\ListHomeSections;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The product sections of the home page in the panel (docs/features/content/spec.md), with the same order of checks as
 * BannersController. A deletion needs the version.
 */
final readonly class HomeSectionsController
{
    public function __construct(private ContentGateway $content)
    {
    }

    #[Route('/api/v1/admin/content/home-sections', name: 'content_home_sections', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function list(): JsonResponse
    {
        /** @var list<HomeSectionView> $sections */
        $sections = $this->content->read(new ListHomeSections());

        return new JsonResponse(HomeSectionListResponse::of($sections));
    }

    #[Route('/api/v1/admin/content/home-sections/{id}', name: 'content_home_section', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function get(string $id): JsonResponse
    {
        return $this->respond($id);
    }

    #[Route('/api/v1/admin/content/home-sections', name: 'content_create_home_section', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function create(#[RequiredKeysBody] HomeSectionRequest $section): JsonResponse
    {
        $id = Uuid::v7()->toRfc4122();
        $this->content->write(new CreateHomeSection($id, self::data($section)), $section, true);

        $response = $this->respond($id, Response::HTTP_CREATED);
        $response->headers->set('Location', '/api/v1/admin/content/home-sections/'.$id);

        return $response;
    }

    #[Route('/api/v1/admin/content/home-sections/{id}', name: 'content_revise_home_section', methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function revise(string $id, #[RequiredKeysBody] ReviseHomeSectionRequest $section): JsonResponse
    {
        \assert(\is_int($section->version));
        $this->content->write(new ReviseHomeSection($id, $section->version, self::data($section)), $section, true);

        return $this->respond($id);
    }

    #[Route('/api/v1/admin/content/home-sections/{id}', name: 'content_delete_home_section', methods: ['DELETE'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function delete(string $id, Request $request): Response
    {
        // `all()`, not `get()`: a bracketed key (`version[]=1`) must be a violation, not an exception.
        $version = $request->query->all()['version'] ?? null;
        if (!\is_string($version) || 1 !== preg_match('/^[1-9][0-9]{0,17}$/D', $version)) {
            throw new ValidationFailedException($request, new ConstraintViolationList([new ConstraintViolation('Wersja musi być dodatnią liczbą całkowitą.', null, [], $request, 'version', null)]));
        }
        $this->content->write(new DeleteHomeSection($id, (int) $version), $request, true);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function respond(string $id, int $status = Response::HTTP_OK): JsonResponse
    {
        $section = $this->content->read(new GetHomeSection($id));
        \assert($section instanceof HomeSectionView);

        return new JsonResponse(HomeSectionResponse::of($section), $status);
    }

    /**
     * Validated by the payload mapping: the types are right, the values are the domain's to check.
     */
    private static function data(HomeSectionRequest|ReviseHomeSectionRequest $section): HomeSectionData
    {
        \assert(\is_string($section->kind) && \is_string($section->title) && \is_int($section->position) && \is_bool($section->active));
        \assert(null === $section->categoryId || \is_string($section->categoryId));

        return new HomeSectionData($section->kind, $section->title, $section->categoryId, $section->position, $section->active);
    }
}
