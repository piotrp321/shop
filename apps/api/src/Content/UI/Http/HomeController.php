<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\GetHome;
use App\Content\Application\Query\HomeView;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The editable content of the home page for the store (docs/features/content/spec.md). A public read that is not cached
 * by the API (`private, no-store`): the page of the store that shows it is cached by Varnish under the tag `home`.
 */
final readonly class HomeController
{
    public function __construct(private ContentGateway $content)
    {
    }

    #[Route('/api/v1/content/home', name: 'content_home', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $home = $this->content->read(new GetHome());
        \assert($home instanceof HomeView);

        return new JsonResponse(HomeResponse::of($home));
    }
}
