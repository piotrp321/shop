<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Command\CreateHomeSection;
use App\Content\Application\Command\HomeSectionData;
use App\Content\Application\Command\ReviseHomeSection;
use App\Content\Application\Query\GetHomeSection;
use App\Content\Application\Query\HomeSectionView;
use App\Content\Application\Query\ListHomeSections;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * The product sections of the home page in the panel (docs/features/content/spec.md), with the same order of checks as
 * BannersController. A section is never deleted: it is made inactive.
 */
final readonly class HomeSectionsController
{
    public function __construct(private ContentGateway $content)
    {
    }

    #[Route('/api/v1/admin/content/home-sections', name: 'content_home_sections', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listHomeSections',
        summary: 'The sections of the home page',
        description: 'Every section (at most 8) by position. Administrators and marketing.',
        tags: ['Content'],
        responses: [
            new OA\Response(response: 200, description: 'The sections.', content: new OA\JsonContent(ref: new Model(type: HomeSectionListResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, ContentProblems::FORBIDDEN),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(ContentAttributes::MANAGE_CONTENT)]
    public function list(): JsonResponse
    {
        /** @var list<HomeSectionView> $sections */
        $sections = $this->content->read(new ListHomeSections());

        return new JsonResponse(HomeSectionListResponse::of($sections));
    }

    #[Route('/api/v1/admin/content/home-sections/{id}', name: 'content_home_section', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getHomeSection',
        summary: 'A section of the home page',
        description: 'Administrators and marketing.',
        tags: ['Content'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Section id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The section.', content: new OA\JsonContent(ref: new Model(type: HomeSectionResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, ContentProblems::FORBIDDEN),
            new ProblemResponse(404, ContentProblems::NO_SECTION),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(ContentAttributes::MANAGE_CONTENT)]
    public function get(string $id): JsonResponse
    {
        return $this->respond($id);
    }

    #[Route('/api/v1/admin/content/home-sections', name: 'content_create_home_section', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'createHomeSection',
        summary: 'Create a section of the home page',
        description: 'Administrators and marketing. At most 8 sections exist; a section is never deleted, it is made inactive with `active` false. '
            .'A `category` section needs an existing category, the other kinds have none. The home page of the store is purged.',
        tags: ['Content'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: HomeSectionRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The created section (`Location` names it).', content: new OA\JsonContent(ref: new Model(type: HomeSectionResponse::class))),
            new ProblemResponse(400, ContentProblems::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, ContentProblems::FORBIDDEN),
            new ProblemResponse(409, 'There are 8 sections already (problem details, `content-limit-reached`). Nothing is changed.'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, ContentProblems::INVALID_SECTION),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(ContentAttributes::MANAGE_CONTENT)]
    public function create(#[RequiredKeysBody] HomeSectionRequest $section): JsonResponse
    {
        $id = Uuid::v7()->toRfc4122();
        $this->content->write(new CreateHomeSection($id, self::data($section)), $section, true);

        $response = $this->respond($id, Response::HTTP_CREATED);
        $response->headers->set('Location', '/api/v1/admin/content/home-sections/'.$id);

        return $response;
    }

    #[Route('/api/v1/admin/content/home-sections/{id}', name: 'content_revise_home_section', methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'reviseHomeSection',
        summary: 'Change a section of the home page',
        description: 'Sends the whole section as it should be, based on the `version` seen. Administrators and marketing. The home page of the store is purged.',
        tags: ['Content'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Section id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ReviseHomeSectionRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The section as saved.', content: new OA\JsonContent(ref: new Model(type: HomeSectionResponse::class))),
            new ProblemResponse(400, ContentProblems::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, ContentProblems::FORBIDDEN),
            new ProblemResponse(404, ContentProblems::NO_SECTION),
            new ProblemResponse(409, ContentProblems::CHANGED),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, ContentProblems::INVALID_SECTION),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(ContentAttributes::MANAGE_CONTENT)]
    public function revise(string $id, #[RequiredKeysBody] ReviseHomeSectionRequest $section): JsonResponse
    {
        \assert(\is_int($section->version));
        $this->content->write(new ReviseHomeSection($id, $section->version, self::data($section)), $section, true);

        return $this->respond($id);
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
