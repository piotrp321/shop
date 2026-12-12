<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\GetInfoPage;
use App\Content\Application\Query\InfoPageView;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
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
    #[OA\Get(
        operationId: 'getInfoPage',
        summary: 'An information page',
        description: 'The title, the introduction and the sections of one of the fixed information pages. No token is needed.',
        tags: ['Content'],
        parameters: [
            new OA\Parameter(name: 'slug', in: 'path', required: true, description: 'The address of the page.', schema: new OA\Schema(type: 'string', enum: ['kontakt', 'dostawa-i-platnosci', 'zwroty-i-reklamacje', 'regulamin', 'o-demo', 'polityka-prywatnosci'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The page.', content: new OA\JsonContent(ref: new Model(type: PublicPageResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_OPTIONAL_TOKEN),
            new ProblemResponse(404, 'No such page, also one that was never saved (problem details).'),
            new ProblemResponse(503, ProblemResponse::OPTIONAL_ISSUER_UNAVAILABLE),
        ],
    )]
    public function __invoke(string $slug): JsonResponse
    {
        $page = $this->content->read(new GetInfoPage($slug));
        \assert($page instanceof InfoPageView);

        return new JsonResponse(PublicPageResponse::of($page));
    }
}
