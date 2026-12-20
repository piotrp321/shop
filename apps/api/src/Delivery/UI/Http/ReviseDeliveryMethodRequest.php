<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/delivery-methods/{id}: the whole method as the administrator wants it and the version it
 * is based on. The same rules as CreateDeliveryMethodRequest; every key is required (RequiredKeysBody).
 */
final readonly class ReviseDeliveryMethodRequest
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
            new Assert\NotNull(message: DeliveryMethodBodyRules::VERSION),
            new Assert\Type('integer', message: DeliveryMethodBodyRules::VERSION_VALUE),
            new Assert\Positive(message: DeliveryMethodBodyRules::VERSION_VALUE),
        ])]
        public mixed $version,
        #[Assert\Sequentially([
            new Assert\NotNull(message: DeliveryMethodBodyRules::KIND),
            new Assert\Type('string', message: DeliveryMethodBodyRules::KIND),
            new Assert\Choice(choices: ['courier', 'pickup_point'], message: DeliveryMethodBodyRules::KIND),
        ])]
        public mixed $kind = null,
    ) {
    }
}
