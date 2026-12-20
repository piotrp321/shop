<?php

declare(strict_types=1);

namespace App\Configuration\UI\Http;

use App\Configuration\Domain\SellerDetails;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/shop-settings: every setting as the administrator wants it and the version it is based on.
 * Every key is required (RequiredKeysBody).
 */
#[OA\Schema(description: 'The business settings of the shop as they should be.', required: ['sellerName', 'sellerNip', 'sellerStreet', 'sellerPostalCode', 'sellerCity', 'ksefEnabled', 'ksefSimulateRejections', 'version'])]
final readonly class ReviseShopSettingsRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: '1 to 200 characters once trimmed of white space and invisible characters at the ends, with a visible character, without control characters or line separators.', maxLength: SellerDetails::MAX_NAME_LENGTH, example: 'Sklep Demo sp. z o.o.')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::SELLER_NAME),
            new Assert\Type('string', message: ShopSettingsBodyRules::SELLER_NAME),
            new Assert\Callback(ShopSettingsBodyRules::SELLER_NAME_VALUE),
        ])]
        public mixed $sellerName,
        #[OA\Property(type: 'string', description: 'Ten digits beginning with a tax office code (no 0 first, not 00 after it) with a valid checksum; spaces and hyphens are removed.', example: '123-456-32-18')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::SELLER_NIP),
            new Assert\Type('string', message: ShopSettingsBodyRules::SELLER_NIP),
            new Assert\Callback(ShopSettingsBodyRules::SELLER_NIP_VALUE),
        ])]
        public mixed $sellerNip,
        #[OA\Property(type: 'string', description: 'The street with its number: 1 to 100 characters once trimmed, by the rule of texts.', maxLength: SellerDetails::MAX_STREET_LENGTH, example: 'ul. Prosta 1')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::SELLER_STREET),
            new Assert\Type('string', message: ShopSettingsBodyRules::SELLER_STREET),
            new Assert\Callback(ShopSettingsBodyRules::SELLER_STREET_VALUE),
        ])]
        public mixed $sellerStreet,
        #[OA\Property(type: 'string', description: 'NN-NNN once trimmed.', example: '00-001')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::SELLER_POSTAL_CODE),
            new Assert\Type('string', message: ShopSettingsBodyRules::SELLER_POSTAL_CODE),
            new Assert\Callback(ShopSettingsBodyRules::SELLER_POSTAL_CODE_VALUE),
        ])]
        public mixed $sellerPostalCode,
        #[OA\Property(type: 'string', description: '1 to 60 characters once trimmed, by the rule of texts.', maxLength: SellerDetails::MAX_CITY_LENGTH, example: 'Warszawa')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::SELLER_CITY),
            new Assert\Type('string', message: ShopSettingsBodyRules::SELLER_CITY),
            new Assert\Callback(ShopSettingsBodyRules::SELLER_CITY_VALUE),
        ])]
        public mixed $sellerCity,
        #[OA\Property(type: 'boolean', description: 'New documents are sent to the KSeF fake.', example: true)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::KSEF_ENABLED),
            new Assert\Type('bool', message: ShopSettingsBodyRules::KSEF_ENABLED),
        ])]
        public mixed $ksefEnabled,
        #[OA\Property(type: 'boolean', description: 'The KSeF fake refuses the documents sent to it.', example: false)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::KSEF_SIMULATE_REJECTIONS),
            new Assert\Type('bool', message: ShopSettingsBodyRules::KSEF_SIMULATE_REJECTIONS),
        ])]
        public mixed $ksefSimulateRejections,
        #[OA\Property(type: 'integer', description: 'The `version` of the settings the change is based on.', minimum: 1, example: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ShopSettingsBodyRules::VERSION),
            new Assert\Type('integer', message: ShopSettingsBodyRules::VERSION_VALUE),
            new Assert\Positive(message: ShopSettingsBodyRules::VERSION_VALUE),
        ])]
        public mixed $version,
    ) {
    }
}
