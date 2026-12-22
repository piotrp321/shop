<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Content\Application\Command\InfoPageData;
use App\Content\Application\Command\ReviseInfoPage;
use App\Content\Application\Query\GetInfoPage;
use App\Content\Application\Query\InfoPageView;
use App\Content\Application\Query\ListInfoPages;
use App\Shared\UI\Http\RequiredKeysBody;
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
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function list(): JsonResponse
    {
        /** @var list<InfoPageView> $pages */
        $pages = $this->content->read(new ListInfoPages());

        return new JsonResponse(InfoPageListResponse::of($pages));
    }

    #[Route('/api/v1/admin/content/pages/{slug}', name: 'content_page_admin', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function get(string $slug): JsonResponse
    {
        return $this->respond($slug);
    }

    #[Route('/api/v1/admin/content/pages/{slug}', name: 'content_revise_page', methods: ['PUT'])]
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
