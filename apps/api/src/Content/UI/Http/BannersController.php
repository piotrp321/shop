<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Content\Application\Command\BannerData;
use App\Content\Application\Command\CreateBanner;
use App\Content\Application\Command\DeleteBanner;
use App\Content\Application\Command\ReviseBanner;
use App\Content\Application\Query\BannerView;
use App\Content\Application\Query\GetBanner;
use App\Content\Application\Query\ListBanners;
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
 * The banners of the home page in the panel (docs/features/content/spec.md). The checks run in this order: the token
 * (401), the permission (403), the body (400, 415, 422 for its shape), then the banner (404), the values the domain refuses
 * and the photo (422, each at its field), the version and the limit (409). A deletion needs the version (400, 404, 409).
 */
final readonly class BannersController
{
    public function __construct(private ContentGateway $content)
    {
    }

    #[Route('/api/v1/admin/content/banners', name: 'content_banners', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function list(): JsonResponse
    {
        /** @var list<BannerView> $banners */
        $banners = $this->content->read(new ListBanners());

        return new JsonResponse(BannerListResponse::of($banners));
    }

    #[Route('/api/v1/admin/content/banners/{id}', name: 'content_banner', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function get(string $id): JsonResponse
    {
        return $this->respond($id);
    }

    #[Route('/api/v1/admin/content/banners', name: 'content_create_banner', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function create(#[RequiredKeysBody] BannerRequest $banner): JsonResponse
    {
        $id = Uuid::v7()->toRfc4122();
        $this->content->write(new CreateBanner($id, self::data($banner)), $banner, true);

        $response = $this->respond($id, Response::HTTP_CREATED);
        $response->headers->set('Location', '/api/v1/admin/content/banners/'.$id);

        return $response;
    }

    #[Route('/api/v1/admin/content/banners/{id}', name: 'content_revise_banner', methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function revise(string $id, #[RequiredKeysBody] ReviseBannerRequest $banner): JsonResponse
    {
        \assert(\is_int($banner->version));
        $this->content->write(new ReviseBanner($id, $banner->version, self::data($banner)), $banner, true);

        return $this->respond($id);
    }

    #[Route('/api/v1/admin/content/banners/{id}', name: 'content_delete_banner', methods: ['DELETE'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function delete(string $id, Request $request): Response
    {
        // `all()`, not `get()`: a bracketed key (`version[]=1`) must be a violation, not an exception.
        $version = $request->query->all()['version'] ?? null;
        if (!\is_string($version) || 1 !== preg_match('/^[1-9][0-9]{0,17}$/D', $version)) {
            throw new ValidationFailedException($request, new ConstraintViolationList([new ConstraintViolation('Wersja musi być dodatnią liczbą całkowitą.', null, [], $request, 'version', null)]));
        }
        $this->content->write(new DeleteBanner($id, (int) $version), $request, true);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function respond(string $id, int $status = Response::HTTP_OK): JsonResponse
    {
        $banner = $this->content->read(new GetBanner($id));
        \assert($banner instanceof BannerView);

        return new JsonResponse(BannerResponse::of($banner), $status);
    }

    /**
     * Validated by the payload mapping: the types are right, the values are the domain's to check.
     */
    private static function data(BannerRequest|ReviseBannerRequest $banner): BannerData
    {
        \assert(\is_int($banner->position) && \is_string($banner->imageKey) && \is_string($banner->imageAlt) && \is_string($banner->title) && \is_bool($banner->active));
        \assert((null === $banner->eyebrow || \is_string($banner->eyebrow)) && (null === $banner->text || \is_string($banner->text)));
        \assert((null === $banner->linkPath || \is_string($banner->linkPath)) && (null === $banner->linkLabel || \is_string($banner->linkLabel)));

        return new BannerData(
            $banner->position,
            $banner->imageKey,
            $banner->imageAlt,
            $banner->eyebrow,
            $banner->title,
            $banner->text,
            $banner->linkPath,
            $banner->linkLabel,
            $banner->active,
            Moment::parse($banner->visibleFrom),
            Moment::parse($banner->visibleUntil),
        );
    }
}
