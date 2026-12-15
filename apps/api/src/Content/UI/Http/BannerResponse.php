<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\BannerView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A banner of the home page, as the panel sees it.', required: ['id', 'position', 'imageKey', 'imageAlt', 'image', 'eyebrow', 'title', 'text', 'linkPath', 'linkLabel', 'active', 'display', 'visibleFrom', 'visibleUntil', 'version'])]
final readonly class BannerResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(description: 'Ascending position among the banners.', example: 0)]
        public int $position,
        #[OA\Property(description: 'The key of the stored photo.', example: 'originals/0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef.jpg')]
        public string $imageKey,
        #[OA\Property(example: 'Turysta na szlaku w górach')]
        public string $imageAlt,
        #[OA\Property(ref: new Model(type: BannerImageResponse::class))]
        public BannerImageResponse $image,
        #[OA\Property(nullable: true, example: 'Nowa kolekcja')]
        public ?string $eyebrow,
        #[OA\Property(example: 'Sprzęt na każdą wyprawę')]
        public string $title,
        #[OA\Property(nullable: true)]
        public ?string $text,
        #[OA\Property(description: 'An internal path of the store; null without a link.', nullable: true, example: '/turystyka')]
        public ?string $linkPath,
        #[OA\Property(nullable: true, example: 'Zobacz ofertę')]
        public ?string $linkLabel,
        #[OA\Property(example: true)]
        public bool $active,
        #[OA\Property(description: 'What the store does with the banner at the moment of the read: shown (`visible`), active but its window has not begun (`scheduled`) or is over (`ended`), or switched off (`inactive`).', enum: ['visible', 'scheduled', 'ended', 'inactive'], example: 'visible')]
        public string $display,
        #[OA\Property(type: 'string', format: 'date-time', nullable: true, example: '2026-12-01T00:00:00Z')]
        public ?string $visibleFrom,
        #[OA\Property(type: 'string', format: 'date-time', nullable: true, example: '2026-12-31T00:00:00Z')]
        public ?string $visibleUntil,
        #[OA\Property(description: 'Version of the banner, for the optimistic locking of changes.', example: 1)]
        public int $version,
    ) {
    }

    public static function of(BannerView $banner): self
    {
        return new self(
            $banner->id,
            $banner->position,
            $banner->imageKey,
            $banner->imageAlt,
            BannerImageResponse::of($banner->image),
            $banner->eyebrow,
            $banner->title,
            $banner->text,
            $banner->linkPath,
            $banner->linkLabel,
            $banner->active,
            $banner->display->value,
            Moment::format($banner->visibleFrom),
            Moment::format($banner->visibleUntil),
            $banner->version,
        );
    }
}
