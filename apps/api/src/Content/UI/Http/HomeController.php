<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\GetHome;
use App\Content\Application\Query\HomeView;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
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
    #[OA\Get(
        operationId: 'getHomeContent',
        summary: 'The editable content of the home page',
        description: 'The banners whose window of display includes now (active ones, by position), the active sections by position '
            .'and the ids of the featured categories in their order. Without any of them the lists are empty. No token is needed.',
        tags: ['Content'],
        responses: [
            new OA\Response(response: 200, description: 'The content of the home page.', content: new OA\JsonContent(ref: new Model(type: HomeResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_OPTIONAL_TOKEN),
            new ProblemResponse(503, ProblemResponse::OPTIONAL_ISSUER_UNAVAILABLE),
        ],
    )]
    public function __invoke(): JsonResponse
    {
        $home = $this->content->read(new GetHome());
        \assert($home instanceof HomeView);

        return new JsonResponse(HomeResponse::of($home));
    }
}
