<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeBannerView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A banner of the home page, as the store shows it.', required: ['id', 'eyebrow', 'title', 'text', 'linkPath', 'linkLabel', 'image'])]
final readonly class HomeBannerResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(nullable: true, example: 'Nowa kolekcja')]
        public ?string $eyebrow,
        #[OA\Property(example: 'Sprzęt na każdą wyprawę')]
        public string $title,
        #[OA\Property(nullable: true)]
        public ?string $text,
        #[OA\Property(description: 'An internal path of the store; null without a link.', nullable: true, example: '/turystyka')]
        public ?string $linkPath,
        #[OA\Property(description: 'The label of the button; null without a link.', nullable: true, example: 'Zobacz ofertę')]
        public ?string $linkLabel,
        #[OA\Property(ref: new Model(type: BannerImageResponse::class))]
        public BannerImageResponse $image,
    ) {
    }

    public static function of(HomeBannerView $banner): self
    {
        return new self($banner->id, $banner->eyebrow, $banner->title, $banner->text, $banner->linkPath, $banner->linkLabel, BannerImageResponse::of($banner->image));
    }
}
