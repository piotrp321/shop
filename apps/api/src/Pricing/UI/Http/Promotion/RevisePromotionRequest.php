<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Pricing\Application\Command\PromotionTerms;
use App\Pricing\Domain\Promotion\Promotion;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of PUT /api/v1/admin/promotions/{id}: the whole promotion as the staff member wants it, and the version it is
 * based on. Strict types like PromotionRequest; every key is required.
 */
final readonly class RevisePromotionRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Nazwa promocji jest wymagana.'),
            new Assert\Type('string', message: 'Nazwa promocji musi być tekstem.'),
        ])]
        public mixed $name,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Rodzaj promocji jest wymagany.'),
            new Assert\Choice(choices: ['catalog', 'cart'], message: 'Rodzaj promocji musi być katalogowy albo koszykowy.'),
        ])]
        public mixed $type,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Rodzaj obniżki jest wymagany.'),
            new Assert\Choice(choices: ['percent', 'amount', 'free_delivery'], message: 'Rodzaj obniżki musi być procentowy, kwotowy albo darmową dostawą.'),
        ])]
        public mixed $benefitKind,
        #[Assert\Type('integer', message: 'Wartość obniżki musi być liczbą całkowitą.')]
        public mixed $benefitValue,
        public mixed $startsAt,
        #[Assert\NotNull(message: PromotionBodyRules::MOMENT)]
        public mixed $endsAt,
        #[Assert\NotNull(message: PromotionBodyRules::VARIANT_LIST)]
        public mixed $variantIds,
        public mixed $categoryId,
        #[Assert\Type('integer', message: 'Minimalna wartość zamówienia musi być liczbą całkowitą.')]
        public mixed $minimumOrderGross,
        #[Assert\Sequentially([new Assert\NotNull(message: PromotionBodyRules::FLAG), new Assert\Type('bool', message: PromotionBodyRules::FLAG)])]
        public mixed $combinesWithCatalog,
        #[Assert\Sequentially([new Assert\NotNull(message: PromotionBodyRules::FLAG), new Assert\Type('bool', message: PromotionBodyRules::FLAG)])]
        public mixed $combinesWithCart,
        #[Assert\Sequentially([new Assert\NotNull(message: PromotionBodyRules::FLAG), new Assert\Type('bool', message: PromotionBodyRules::FLAG)])]
        public mixed $combinesWithCode,
        #[Assert\Sequentially([new Assert\NotNull(message: PromotionBodyRules::FLAG), new Assert\Type('bool', message: PromotionBodyRules::FLAG)])]
        public mixed $combinesWithFreeDelivery,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja promocji jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja promocji musi być liczbą całkowitą.'),
        ])]
        public mixed $version,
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
