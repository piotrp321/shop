<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use App\Catalog\Application\Query\GetCategoryRedirect;
use App\Catalog\Domain\Category\CategorySlugPath;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Where an old address of a category leads (spec ADMIN-FEATURES, 4 "Przekierowania"): the store asks for an address
 * outside the tree and redirects to the answer. Public and cached by Varnish under the tag `catalog`, so a change of
 * the tree (CategoryTreeChanged) refreshes it.
 */
final class CategoryRedirectController
{
    use HandleTrait;

    private const string INVALID = 'Adres kategorii to od 1 do 4 slugów rozdzielonych ukośnikiem.';

    public function __construct(MessageBusInterface $queryBus, private readonly CacheTagger $cacheTagger)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/categories/redirect', name: 'catalog_category_redirect', methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    public function __invoke(Request $request): JsonResponse
    {
        // `all()`, not `get()`: a bracketed key (`path[]=…`) must be a violation, not an exception.
        $path = $request->query->all()['path'] ?? null;
        try {
            $slugPath = \is_string($path) ? CategorySlugPath::fromString($path) : throw new \InvalidArgumentException('The path is not a text.');
        } catch (\InvalidArgumentException) {
            throw new ValidationFailedException($path, new ConstraintViolationList([new ConstraintViolation(self::INVALID, null, [], $path, 'path', \is_string($path) ? $path : null)]));
        }

        /** @var string|null $current */
        $current = $this->handle(new GetCategoryRedirect($slugPath));

        // Built here, not thrown, so the 404 carries the cache headers too: Varnish keeps it for 60 seconds under `catalog`.
        $response = null === $current
            ? new JsonResponse(['type' => 'about:blank', 'title' => Response::$statusTexts[Response::HTTP_NOT_FOUND], 'status' => Response::HTTP_NOT_FOUND, 'detail' => 'Nie ma przekierowania dla tego adresu.'], Response::HTTP_NOT_FOUND, ['Content-Type' => 'application/problem+json'])
            : new JsonResponse(new CategoryRedirectResponse($current));
        $response->setPublic();
        $response->setMaxAge(60);
        $this->cacheTagger->tag($response, [CacheTags::CATALOG]);

        return $response;
    }
}
