<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\GetInfoPage;
use App\Content\Application\Query\InfoPageView;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An information page for the store (docs/features/content/spec.md). A public read that is not cached by the API.
 */
final readonly class PublicPageController
{
    public function __construct(private ContentGateway $content)
    {
    }

    #[Route('/api/v1/content/pages/{slug}', name: 'content_page', methods: ['GET'])]
    public function __invoke(string $slug): JsonResponse
    {
        $page = $this->content->read(new GetInfoPage($slug));
        \assert($page instanceof InfoPageView);

        return new JsonResponse(PublicPageResponse::of($page));
    }
}
