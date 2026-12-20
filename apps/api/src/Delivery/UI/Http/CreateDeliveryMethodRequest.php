<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/delivery-methods. Strict types; every key is required (RequiredKeysBody), also the ones
 * that may be null.
 */
final readonly class CreateDeliveryMethodRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: DeliveryMethodBodyRules::NAME),
            new Assert\Type('string', message: DeliveryMethodBodyRules::NAME),
            new Assert\Callback(DeliveryMethodBodyRules::NAME_VALUE),
        ])]
        public mixed $name,
        #[Assert\Sequentially([
            new Assert\Type('string', message: DeliveryMethodBodyRules::DESCRIPTION_TYPE),
            new Assert\Callback(DeliveryMethodBodyRules::DESCRIPTION_VALUE),
        ])]
        public mixed $description,
        #[Assert\Sequentially([
            new Assert\NotNull(message: DeliveryMethodBodyRules::PRICE),
            new Assert\Type('integer', message: DeliveryMethodBodyRules::PRICE_TYPE),
            new Assert\Callback(DeliveryMethodBodyRules::PRICE_VALUE),
        ])]
        public mixed $priceGross,
        #[Assert\Sequentially([
            new Assert\Type('integer', message: DeliveryMethodBodyRules::FREE_FROM_TYPE),
            new Assert\Callback(DeliveryMethodBodyRules::FREE_FROM_VALUE),
        ])]
        public mixed $freeFromGross,
        #[Assert\Sequentially([
            new Assert\NotNull(message: DeliveryMethodBodyRules::ACTIVE),
            new Assert\Type('bool', message: DeliveryMethodBodyRules::ACTIVE),
        ])]
        public mixed $active,
        #[Assert\Sequentially([
            new Assert\NotNull(message: DeliveryMethodBodyRules::POSITION),
            new Assert\Type('integer', message: DeliveryMethodBodyRules::POSITION),
            new Assert\Callback(DeliveryMethodBodyRules::POSITION_VALUE),
        ])]
        public mixed $position,
        #[Assert\Sequentially([
            new Assert\Type('string', message: DeliveryMethodBodyRules::TEMPLATE_TYPE),
            new Assert\Callback(DeliveryMethodBodyRules::TEMPLATE_VALUE),
        ])]
        public mixed $trackingUrlTemplate,
        #[Assert\Sequentially([
            new Assert\NotNull(message: DeliveryMethodBodyRules::KIND),
            new Assert\Type('string', message: DeliveryMethodBodyRules::KIND),
            new Assert\Choice(choices: ['courier', 'pickup_point'], message: DeliveryMethodBodyRules::KIND),
        ])]
        public mixed $kind = null,
    ) {
    }
}
