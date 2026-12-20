<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\DiscountCode;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/discount-codes. Every key is required (the nullable ones may be null). DiscountCodeBodyReader gives a missing one as MissingKey, a violation at its field. The values are
 * taken as JSON gives them and validated, never cast: a number in a string or with a fraction (also `10.0`) is a
 * violation. The actor is never part of the body, it comes from the token.
 */
final readonly class CreateDiscountCodeRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\Callback(DiscountCodeBodyRules::KEY_GIVEN),
            new Assert\NotNull(message: 'Kod ma 3–32 znaki: litery, cyfry i myślnik.'),
            new Assert\Type('string', message: 'Kod ma 3–32 znaki: litery, cyfry i myślnik.'),
        ])]
        public mixed $code,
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
    ) {
    }

    #[Assert\Callback]
    public function validateMoments(ExecutionContextInterface $context): void
    {
        DiscountCodeBodyRules::validate($context, $this->startsAt, $this->endsAt);
    }
}
