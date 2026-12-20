<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\DiscountCode;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of PUT /api/v1/admin/discount-codes/{id}: the whole code as the staff member wants it, without its text (it
 * never changes), and the version it is based on. Strict types like CreateDiscountCodeRequest; every key is required (DiscountCodeBodyReader).
 */
final readonly class ReviseDiscountCodeRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\Callback(DiscountCodeBodyRules::KEY_GIVEN),
            new Assert\NotNull(message: DiscountCodeBodyRules::KIND),
            new Assert\Type('string', message: DiscountCodeBodyRules::KIND),
            new Assert\Choice(choices: DiscountCodeBodyRules::KINDS, message: DiscountCodeBodyRules::KIND),
        ])]
        public mixed $kind,
        #[Assert\Sequentially([
            new Assert\Callback(DiscountCodeBodyRules::KEY_GIVEN),
            new Assert\NotNull(message: DiscountCodeBodyRules::VALUE),
            new Assert\Type('integer', message: DiscountCodeBodyRules::VALUE),
        ])]
        public mixed $value,
        #[Assert\Sequentially([
            new Assert\Callback(DiscountCodeBodyRules::KEY_GIVEN),
            new Assert\Type('integer', message: DiscountCodeBodyRules::MINIMUM),
        ])]
        public mixed $minimumOrderGross,
        public mixed $startsAt,
        public mixed $endsAt,
        #[Assert\Sequentially([
            new Assert\Callback(DiscountCodeBodyRules::KEY_GIVEN),
            new Assert\Type('integer', message: DiscountCodeBodyRules::USAGE_LIMIT),
        ])]
        public mixed $usageLimit,
        #[Assert\Sequentially([
            new Assert\Callback(DiscountCodeBodyRules::KEY_GIVEN),
            new Assert\NotNull(message: DiscountCodeBodyRules::ENABLED),
            new Assert\Type('bool', message: DiscountCodeBodyRules::ENABLED),
        ])]
        public mixed $enabled,
        #[Assert\Sequentially([
            new Assert\Callback(DiscountCodeBodyRules::KEY_GIVEN),
            new Assert\NotNull(message: DiscountCodeBodyRules::COMBINES),
            new Assert\Type('bool', message: DiscountCodeBodyRules::COMBINES),
        ])]
        public mixed $combinesWithCatalog,
        #[Assert\Sequentially([
            new Assert\Callback(DiscountCodeBodyRules::KEY_GIVEN),
            new Assert\NotNull(message: DiscountCodeBodyRules::COMBINES),
            new Assert\Type('bool', message: DiscountCodeBodyRules::COMBINES),
        ])]
        public mixed $combinesWithCart,
        #[Assert\Sequentially([
            new Assert\Callback(DiscountCodeBodyRules::KEY_GIVEN),
            new Assert\NotNull(message: DiscountCodeBodyRules::COMBINES),
            new Assert\Type('bool', message: DiscountCodeBodyRules::COMBINES),
        ])]
        public mixed $combinesWithFreeDelivery,
        #[Assert\Sequentially([
            new Assert\Callback(DiscountCodeBodyRules::KEY_GIVEN),
            new Assert\NotNull(message: DiscountCodeBodyRules::VERSION),
            new Assert\Type('integer', message: DiscountCodeBodyRules::VERSION),
            new Assert\Positive(message: DiscountCodeBodyRules::VERSION),
        ])]
        public mixed $version,
    ) {
    }

    #[Assert\Callback]
    public function validateMoments(ExecutionContextInterface $context): void
    {
        DiscountCodeBodyRules::validate($context, $this->startsAt, $this->endsAt);
    }
}
