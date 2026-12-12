<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Domain\BannerContent;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/content/banners/{id}. Strict types; every key is required (RequiredKeysBody), also the ones that may be
 * null. The types are checked here, the values by the domain (ContentGateway).
 */
#[OA\Schema(description: 'A banner as it should be.', required: ['position', 'imageKey', 'imageAlt', 'eyebrow', 'title', 'text', 'linkPath', 'linkLabel', 'active', 'visibleFrom', 'visibleUntil', 'version'])]
final readonly class ReviseBannerRequest
{
    public function __construct(
        #[OA\Property(type: 'integer', description: 'Ascending position among the banners (0 to 999); one position is ordered by creation.', maximum: 999, minimum: 0, example: 0)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::POSITION),
            new Assert\Type('integer', message: ContentBodyRules::POSITION),
        ])]
        public mixed $position,

        #[OA\Property(type: 'string', description: 'The key of the photo returned by `POST /api/v1/admin/product-images`; the photo must exist (422 otherwise).', example: 'originals/0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef.jpg')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::IMAGE_KEY),
            new Assert\Type('string', message: ContentBodyRules::IMAGE_KEY),
        ])]
        public mixed $imageKey,

        #[OA\Property(type: 'string', description: 'Alternative text of the photo: 1 to 200 characters once trimmed, without control characters.', maxLength: BannerContent::ALT_MAX, example: 'Turysta na szlaku w górach')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::IMAGE_ALT),
            new Assert\Type('string', message: ContentBodyRules::IMAGE_ALT),
        ])]
        public mixed $imageAlt,

        #[OA\Property(type: 'string', description: 'The small label above the title: up to 60 characters once trimmed. Null or blank: none.', maxLength: BannerContent::EYEBROW_MAX, nullable: true, example: 'Nowa kolekcja')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: ContentBodyRules::EYEBROW_TYPE),
        ])]
        public mixed $eyebrow,

        #[OA\Property(type: 'string', description: 'The title: 1 to 80 characters once trimmed, without control characters.', maxLength: BannerContent::TITLE_MAX, example: 'Sprzęt na każdą wyprawę')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::TITLE),
            new Assert\Type('string', message: ContentBodyRules::TITLE),
        ])]
        public mixed $title,

        #[OA\Property(type: 'string', description: 'The text under the title: up to 200 characters once trimmed. Null or blank: none.', maxLength: BannerContent::TEXT_MAX, nullable: true, example: 'Wszystko, czego potrzebujesz w drodze.')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: ContentBodyRules::TEXT_TYPE),
        ])]
        public mixed $text,

        #[OA\Property(type: 'string', description: 'An internal path of the store that starts with one `/`, without a scheme or a host, up to 200 characters. Null: no link. A link needs `linkLabel`.', maxLength: 200, nullable: true, example: '/turystyka')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: ContentBodyRules::LINK_PATH_TYPE),
        ])]
        public mixed $linkPath,

        #[OA\Property(type: 'string', description: 'The label of the button: up to 40 characters once trimmed. Required with `linkPath`; without a link it is kept and not shown. May be null.', maxLength: BannerContent::LINK_LABEL_MAX, nullable: true, example: 'Zobacz ofertę')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: ContentBodyRules::LINK_LABEL_TYPE),
        ])]
        public mixed $linkLabel,

        #[OA\Property(type: 'boolean', description: 'An inactive banner is never shown.', example: true)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::ACTIVE),
            new Assert\Type('bool', message: ContentBodyRules::ACTIVE),
        ])]
        public mixed $active,

        #[OA\Property(type: 'string', format: 'date-time', description: 'RFC 3339 with a time zone: the banner is shown from this moment. Null: from the start.', nullable: true, example: '2026-12-01T00:00:00+01:00')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: Moment::MESSAGE),
            new Assert\Callback(ContentBodyRules::MOMENT_VALUE),
        ])]
        public mixed $visibleFrom,

        #[OA\Property(type: 'string', format: 'date-time', description: 'RFC 3339 with a time zone, after `visibleFrom`: the banner is shown until before this moment. Null: without an end.', nullable: true, example: '2026-12-31T00:00:00+01:00')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: Moment::MESSAGE),
            new Assert\Callback(ContentBodyRules::MOMENT_VALUE),
        ])]
        public mixed $visibleUntil,

        #[OA\Property(type: 'integer', description: 'The version of the banner the change is based on.', minimum: 1, example: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::VERSION),
            new Assert\Type('integer', message: ContentBodyRules::VERSION),
            new Assert\Callback(ContentBodyRules::VERSION_RANGE),
        ])]
        public mixed $version,
    ) {
    }
}
