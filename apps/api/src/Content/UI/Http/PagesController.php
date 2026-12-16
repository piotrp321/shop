<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Content\Application\Command\InfoPageData;
use App\Content\Application\Command\ReviseInfoPage;
use App\Content\Application\Query\GetInfoPage;
use App\Content\Application\Query\InfoPageView;
use App\Content\Application\Query\ListInfoPages;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The information pages in the panel (docs/features/content/spec.md). The pages are fixed: they are created by the demo
 * seed and only changed here; a change purges nothing (the store reads the page on every request).
 */
final readonly class PagesController
{
    public function __construct(private ContentGateway $content)
    {
    }

    #[Route('/api/v1/admin/content/pages', name: 'content_pages', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listInfoPages',
        summary: 'The information pages',
        description: 'The pages that were saved, in the order of the fixed list of the pages. Requires the `marketing.content.manage` permission.',
        tags: ['Content'],
        responses: [
            new OA\Response(response: 200, description: 'The pages.', content: new OA\JsonContent(ref: new Model(type: InfoPageListResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, ContentProblems::FORBIDDEN),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function list(): JsonResponse
    {
        /** @var list<InfoPageView> $pages */
        $pages = $this->content->read(new ListInfoPages());

        return new JsonResponse(InfoPageListResponse::of($pages));
    }

    #[Route('/api/v1/admin/content/pages/{slug}', name: 'content_page_admin', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getInfoPageForEdit',
        summary: 'An information page',
        description: 'Requires the `marketing.content.manage` permission.',
        tags: ['Content'],
        parameters: [
            new OA\Parameter(name: 'slug', in: 'path', required: true, description: 'The address of the page.', schema: new OA\Schema(type: 'string', enum: ['kontakt', 'dostawa-i-platnosci', 'zwroty-i-reklamacje', 'regulamin', 'o-demo', 'polityka-prywatnosci'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The page.', content: new OA\JsonContent(ref: new Model(type: InfoPageResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, ContentProblems::FORBIDDEN),
            new ProblemResponse(404, ContentProblems::NO_PAGE),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function get(string $slug): JsonResponse
    {
        return $this->respond($slug);
    }

    #[Route('/api/v1/admin/content/pages/{slug}', name: 'content_revise_page', methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'reviseInfoPage',
        summary: 'Change an information page',
        description: 'Sends the whole page as it should be, based on the `version` seen. Requires the `marketing.content.manage` permission.',
        tags: ['Content'],
        parameters: [
            new OA\Parameter(name: 'slug', in: 'path', required: true, description: 'The address of the page.', schema: new OA\Schema(type: 'string', enum: ['kontakt', 'dostawa-i-platnosci', 'zwroty-i-reklamacje', 'regulamin', 'o-demo', 'polityka-prywatnosci'])),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ReviseInfoPageRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The page as saved.', content: new OA\JsonContent(ref: new Model(type: InfoPageResponse::class))),
            new ProblemResponse(400, ContentProblems::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, ContentProblems::FORBIDDEN),
            new ProblemResponse(404, ContentProblems::NO_PAGE),
            new ProblemResponse(409, ContentProblems::CHANGED),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, ContentProblems::INVALID),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function revise(string $slug, #[RequiredKeysBody] ReviseInfoPageRequest $page): JsonResponse
    {
        \assert(\is_string($page->title) && \is_string($page->lead) && \is_array($page->sections) && \is_int($page->version));
        /** @var list<array{heading: string, body: string}> $sections */
        $sections = $page->sections;
        $this->content->write(new ReviseInfoPage($slug, $page->version, new InfoPageData($page->title, $page->lead, $sections)), $page, false);

        return $this->respond($slug);
    }

    private function respond(string $slug): JsonResponse
    {
        $page = $this->content->read(new GetInfoPage($slug));
        \assert($page instanceof InfoPageView);

        return new JsonResponse(InfoPageResponse::of($page));
    }
}
