<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/content/banners/{id}. Strict types; every key is required (RequiredKeysBody), also the ones that may be
 * null. The types are checked here, the values by the domain (ContentGateway).
 */
final readonly class ReviseBannerRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::POSITION),
            new Assert\Type('integer', message: ContentBodyRules::POSITION),
        ])]
        public mixed $position,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::IMAGE_KEY),
            new Assert\Type('string', message: ContentBodyRules::IMAGE_KEY),
        ])]
        public mixed $imageKey,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::IMAGE_ALT),
            new Assert\Type('string', message: ContentBodyRules::IMAGE_ALT),
        ])]
        public mixed $imageAlt,

        #[Assert\Sequentially([
            new Assert\Type('string', message: ContentBodyRules::EYEBROW_TYPE),
        ])]
        public mixed $eyebrow,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::TITLE),
            new Assert\Type('string', message: ContentBodyRules::TITLE),
        ])]
        public mixed $title,

        #[Assert\Sequentially([
            new Assert\Type('string', message: ContentBodyRules::TEXT_TYPE),
        ])]
        public mixed $text,

        #[Assert\Sequentially([
            new Assert\Type('string', message: ContentBodyRules::LINK_PATH_TYPE),
        ])]
        public mixed $linkPath,

        #[Assert\Sequentially([
            new Assert\Type('string', message: ContentBodyRules::LINK_LABEL_TYPE),
        ])]
        public mixed $linkLabel,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::ACTIVE),
            new Assert\Type('bool', message: ContentBodyRules::ACTIVE),
        ])]
        public mixed $active,

        #[Assert\Sequentially([
            new Assert\Type('string', message: Moment::MESSAGE),
            new Assert\Callback(ContentBodyRules::MOMENT_VALUE),
        ])]
        public mixed $visibleFrom,

        #[Assert\Sequentially([
            new Assert\Type('string', message: Moment::MESSAGE),
            new Assert\Callback(ContentBodyRules::MOMENT_VALUE),
        ])]
        public mixed $visibleUntil,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::VERSION),
            new Assert\Type('integer', message: ContentBodyRules::VERSION),
            new Assert\Callback(ContentBodyRules::VERSION_RANGE),
        ])]
        public mixed $version,
    ) {
    }
}
