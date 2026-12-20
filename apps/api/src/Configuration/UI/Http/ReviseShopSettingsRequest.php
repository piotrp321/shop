<?php

declare(strict_types=1);

namespace App\Configuration\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/shop-settings: every setting as the administrator wants it and the version it is based on.
 * Every key is required (RequiredKeysBody).
 */
final readonly class ReviseShopSettingsRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::SELLER_NAME),
            new Assert\Type('string', message: ShopSettingsBodyRules::SELLER_NAME),
            new Assert\Callback(ShopSettingsBodyRules::SELLER_NAME_VALUE),
        ])]
        public mixed $sellerName,
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::SELLER_NIP),
            new Assert\Type('string', message: ShopSettingsBodyRules::SELLER_NIP),
            new Assert\Callback(ShopSettingsBodyRules::SELLER_NIP_VALUE),
        ])]
        public mixed $sellerNip,
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::SELLER_STREET),
            new Assert\Type('string', message: ShopSettingsBodyRules::SELLER_STREET),
            new Assert\Callback(ShopSettingsBodyRules::SELLER_STREET_VALUE),
        ])]
        public mixed $sellerStreet,
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::SELLER_POSTAL_CODE),
            new Assert\Type('string', message: ShopSettingsBodyRules::SELLER_POSTAL_CODE),
            new Assert\Callback(ShopSettingsBodyRules::SELLER_POSTAL_CODE_VALUE),
        ])]
        public mixed $sellerPostalCode,
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::SELLER_CITY),
            new Assert\Type('string', message: ShopSettingsBodyRules::SELLER_CITY),
            new Assert\Callback(ShopSettingsBodyRules::SELLER_CITY_VALUE),
        ])]
        public mixed $sellerCity,
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::KSEF_ENABLED),
            new Assert\Type('bool', message: ShopSettingsBodyRules::KSEF_ENABLED),
        ])]
        public mixed $ksefEnabled,
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::KSEF_SIMULATE_REJECTIONS),
            new Assert\Type('bool', message: ShopSettingsBodyRules::KSEF_SIMULATE_REJECTIONS),
        ])]
        public mixed $ksefSimulateRejections,
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::VERSION),
            new Assert\Type('integer', message: ShopSettingsBodyRules::VERSION_VALUE),
            new Assert\Positive(message: ShopSettingsBodyRules::VERSION_VALUE),
        ])]
        public mixed $version,
    ) {
    }
}
