<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Pricing\Application\Command\PromotionTerms;
use App\Pricing\Domain\Promotion\Promotion;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/promotions. Every key is required (`startsAt` may be null). The values are taken as JSON
 * gives them and validated, never cast: a number in a string or with a fraction (also `20.0`) is a violation. The actor
 * is never part of the body, it comes from the token.
 */
#[OA\Schema(description: 'A new promotion.', required: ['name', 'type', 'benefitKind', 'benefitValue', 'startsAt', 'endsAt', 'variantIds', 'categoryId', 'minimumOrderGross', 'combinesWithCatalog', 'combinesWithCart', 'combinesWithCode', 'combinesWithFreeDelivery'])]
final readonly class PromotionRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: '1 to 100 characters once trimmed of white space and invisible characters at the ends, with a visible character, without control characters or line separators.', maxLength: Promotion::MAX_NAME_LENGTH, example: 'Jesień w górach')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Nazwa promocji jest wymagana.'),
            new Assert\Type('string', message: 'Nazwa promocji musi być tekstem.'),
        ])]
        public mixed $name,
        #[OA\Property(type: 'string', description: '`catalog` lowers the prices of variants or of a category; `cart` gives an automatic discount or the free delivery to an order from its minimum value.', enum: ['catalog', 'cart'], example: 'catalog')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Rodzaj promocji jest wymagany.'),
            new Assert\Choice(choices: ['catalog', 'cart'], message: 'Rodzaj promocji musi być katalogowy albo koszykowy.'),
        ])]
        public mixed $type,
        #[OA\Property(type: 'string', description: '`percent` or `amount`; `free_delivery` only for a cart promotion.', enum: ['percent', 'amount', 'free_delivery'], example: 'percent')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Rodzaj obniżki jest wymagany.'),
            new Assert\Choice(choices: ['percent', 'amount', 'free_delivery'], message: 'Rodzaj obniżki musi być procentowy, kwotowy albo darmową dostawą.'),
        ])]
        public mixed $benefitKind,
        #[OA\Property(type: 'integer', description: 'A whole percent from 1 to 90, an amount in grosze from 1 to 1000000, null for the free delivery. A catalog amount passes over every variant whose price is at or below it.', nullable: true, example: 20)]
        #[Assert\Type('integer', message: 'Wartość obniżki musi być liczbą całkowitą.')]
        public mixed $benefitValue,
        #[OA\Property(type: 'string', format: 'date-time', description: 'RFC 3339 with a time zone. Null, now or a moment before now: the promotion starts now (at the next whole second). A fraction of a second is cut.', nullable: true, example: '2026-11-11T00:00:00+01:00')]
        public mixed $startsAt,
        #[OA\Property(type: 'string', format: 'date-time', description: 'RFC 3339 with a time zone, after now and the start, at most 90 days after the start. The promotion is in force until before this moment. A fraction of a second is cut.', example: '2026-11-21T00:00:00+01:00')]
        #[Assert\NotNull(message: PromotionBodyRules::MOMENT)]
        public mixed $endsAt,
        #[OA\Property(type: 'array', description: 'A catalog promotion of variants: 1 to 1000 variants, each once; every added one must exist in the catalog and have a current price. Empty for a promotion of a category and a cart promotion.', items: new OA\Items(type: 'string', format: 'uuid'), maxItems: Promotion::MAX_VARIANTS)]
        #[Assert\NotNull(message: PromotionBodyRules::VARIANT_LIST)]
        public mixed $variantIds,
        #[OA\Property(type: 'string', format: 'uuid', description: 'A catalog promotion of a category: the category, which covers its subcategories; the products it holds at each moment are in the promotion. Null otherwise.', nullable: true)]
        public mixed $categoryId,
        #[OA\Property(type: 'integer', description: 'A cart promotion: the minimum gross value of the goods in grosze (after the catalog promotions, before a code and the delivery), above the amount of an amount discount. Null for a catalog promotion.', nullable: true, example: 20000)]
        #[Assert\Type('integer', message: 'Minimalna wartość zamówienia musi być liczbą całkowitą.')]
        public mixed $minimumOrderGross,
        #[OA\Property(type: 'boolean', description: 'May be used with a catalog promotion (ignored for a catalog promotion).')]
        #[Assert\Sequentially([new Assert\NotNull(message: PromotionBodyRules::FLAG), new Assert\Type('bool', message: PromotionBodyRules::FLAG)])]
        public mixed $combinesWithCatalog,
        #[OA\Property(type: 'boolean', description: 'May be used with a cart discount (ignored for a cart discount).')]
        #[Assert\Sequentially([new Assert\NotNull(message: PromotionBodyRules::FLAG), new Assert\Type('bool', message: PromotionBodyRules::FLAG)])]
        public mixed $combinesWithCart,
        #[OA\Property(type: 'boolean', description: 'May be used with a discount code.')]
        #[Assert\Sequentially([new Assert\NotNull(message: PromotionBodyRules::FLAG), new Assert\Type('bool', message: PromotionBodyRules::FLAG)])]
        public mixed $combinesWithCode,
        #[OA\Property(type: 'boolean', description: 'May be used with the free delivery (ignored for the free delivery).')]
        #[Assert\Sequentially([new Assert\NotNull(message: PromotionBodyRules::FLAG), new Assert\Type('bool', message: PromotionBodyRules::FLAG)])]
        public mixed $combinesWithFreeDelivery,
    ) {
    }

    /**
     * The terms of the body, once validated.
     */
    public function terms(): PromotionTerms
    {
        \assert(\is_string($this->type) && \is_string($this->benefitKind) && (null === $this->benefitValue || \is_int($this->benefitValue)));
        \assert(\is_array($this->variantIds) && (null === $this->categoryId || \is_string($this->categoryId)));
        \assert(null === $this->minimumOrderGross || \is_int($this->minimumOrderGross));
        \assert(\is_bool($this->combinesWithCatalog) && \is_bool($this->combinesWithCart) && \is_bool($this->combinesWithCode) && \is_bool($this->combinesWithFreeDelivery));
        /** @var list<string> $variantIds */
        $variantIds = $this->variantIds;

        return new PromotionTerms(
            $this->type, $this->benefitKind, $this->benefitValue, $variantIds, $this->categoryId, $this->minimumOrderGross,
            $this->combinesWithCatalog, $this->combinesWithCart, $this->combinesWithCode, $this->combinesWithFreeDelivery,
        );
    }

    #[Assert\Callback]
    public function validateShape(ExecutionContextInterface $context): void
    {
        PromotionBodyRules::validate($context, $this->startsAt, $this->endsAt, $this->variantIds, $this->categoryId);
    }
}
