<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Domain\Address;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/me/addresses and PUT /api/v1/me/addresses/{id}: every key required, the values taken as JSON
 * gives them and never cast. The rules and messages are the ones of the contact and the address of an order
 * (PlaceCustomerOrderRequest); Address checks them again.
 */
#[OA\Schema(description: 'A saved address of the customer.', required: ['fullName', 'phone', 'street', 'postalCode', 'city'])]
final readonly class AddressRequest
{
    /** The pattern of PlaceGuestOrderRequest: spaces and hyphens anywhere, +48 optional. */
    public const string PHONE_PATTERN = '/^[ -]*(?:\+[ -]*4[ -]*8)?(?:[ -]*[0-9]){9}[ -]*$/D';
    public const string POSTAL_CODE_PATTERN = '/^[0-9]{2}-[0-9]{3}$/D';

    public function __construct(
        #[OA\Property(type: 'string', maxLength: Address::MAX_FULL_NAME_LENGTH, description: 'Full name, 1 to 100 characters by the rule of texts.', example: 'Jan Kowalski')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Imię i nazwisko są wymagane.'),
            new Assert\Type('string', message: 'Imię i nazwisko są wymagane.'),
            new Assert\NotBlank(message: 'Imię i nazwisko są wymagane.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: Address::MAX_FULL_NAME_LENGTH, maxMessage: 'Imię i nazwisko mogą mieć najwyżej 100 znaków.', charsetMessage: 'Imię i nazwisko zawierają niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Imię i nazwisko zawierają niedozwolone znaki.'),
        ])]
        public mixed $fullName = null,
        #[OA\Property(type: 'string', description: 'A Polish phone number: 9 digits, optionally after +48; spaces and hyphens are dropped. Kept as +48 and the 9 digits.', example: '600 100 200')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Numer telefonu jest wymagany.'),
            new Assert\Type('string', message: 'Podaj 9-cyfrowy numer telefonu.'),
            new TextCharacters(message: 'Podaj 9-cyfrowy numer telefonu.'),
            new Assert\NotBlank(message: 'Numer telefonu jest wymagany.', normalizer: [Text::class, 'normalize']),
            new Assert\Regex(pattern: self::PHONE_PATTERN, message: 'Podaj 9-cyfrowy numer telefonu.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $phone = null,
        #[OA\Property(type: 'string', maxLength: Address::MAX_STREET_LENGTH, description: 'Street and number, 1 to 100 characters by the rule of texts.', example: 'ul. Długa 5/3')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Ulica i numer są wymagane.'),
            new Assert\Type('string', message: 'Ulica i numer są wymagane.'),
            new Assert\NotBlank(message: 'Ulica i numer są wymagane.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: Address::MAX_STREET_LENGTH, maxMessage: 'Ulica i numer mogą mieć najwyżej 100 znaków.', charsetMessage: 'Ulica i numer zawierają niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Ulica i numer zawierają niedozwolone znaki.'),
        ])]
        public mixed $street = null,
        #[OA\Property(type: 'string', description: 'Polish postal code NN-NNN.', example: '00-950')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Kod pocztowy jest wymagany.'),
            new Assert\Type('string', message: 'Podaj kod pocztowy w formacie 00-000.'),
            new TextCharacters(message: 'Podaj kod pocztowy w formacie 00-000.'),
            new Assert\NotBlank(message: 'Kod pocztowy jest wymagany.', normalizer: [Text::class, 'normalize']),
            new Assert\Regex(pattern: self::POSTAL_CODE_PATTERN, message: 'Podaj kod pocztowy w formacie 00-000.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $postalCode = null,
        #[OA\Property(type: 'string', maxLength: Address::MAX_CITY_LENGTH, description: 'City, 1 to 60 characters by the rule of texts. The country is always Poland.', example: 'Warszawa')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Miejscowość jest wymagana.'),
            new Assert\Type('string', message: 'Miejscowość jest wymagana.'),
            new Assert\NotBlank(message: 'Miejscowość jest wymagana.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: Address::MAX_CITY_LENGTH, maxMessage: 'Miejscowość może mieć najwyżej 60 znaków.', charsetMessage: 'Miejscowość zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Miejscowość zawiera niedozwolone znaki.'),
        ])]
        public mixed $city = null,
    ) {
    }
}
