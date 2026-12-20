<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\UI\Http\Validation\BillingDetailsFormat;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\MailerAcceptsEmail;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/orders/{orderId}/details (docs/features/order-edit/spec.md). Every key is required (null
 * where the order has none). The values are taken as JSON gives them and validated, never cast, with the rules and
 * messages of the placement (PlaceGuestOrderRequest); which of the address, the point and the billing details the
 * order takes is the order's rule (InvalidOrderDetails, 422 at the field).
 */
#[OA\Schema(description: 'The corrected contact, shipping address or pickup point and billing details of an order before its shipment, based on the version of the order the staff member saw.', required: ['version', 'email', 'fullName', 'phone', 'street', 'postalCode', 'city', 'pickupPointId', 'billingDetails'])]
final readonly class ChangeOrderDetailsRequest
{
    public function __construct(
        #[OA\Property(type: 'integer', description: 'The `version` of the order the change is based on.', minimum: 1, example: 4)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja zamówienia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
        #[OA\Property(type: 'string', format: 'email', maxLength: EmailAddress::MAX_LENGTH, description: 'Email address of the order, by the rules of the placement: at most 254 characters once trimmed of white space and invisible characters at the ends, without control characters or line separators, one the mailer accepts.', example: 'anna.nowak@example.com')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Adres e-mail jest wymagany.'),
            new Assert\Type('string', message: 'Podaj poprawny adres e-mail.'),
            new TextCharacters(message: 'Podaj poprawny adres e-mail.'),
            new Assert\NotBlank(message: 'Adres e-mail jest wymagany.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: EmailAddress::MAX_LENGTH, maxMessage: 'Podaj poprawny adres e-mail.', charsetMessage: 'Podaj poprawny adres e-mail.', normalizer: [Text::class, 'normalize']),
            new Assert\Email(message: 'Podaj poprawny adres e-mail.', normalizer: [Text::class, 'normalize']),
            new MailerAcceptsEmail(),
        ])]
        public mixed $email,
        #[OA\Property(type: 'string', maxLength: Contact::MAX_FULL_NAME_LENGTH, description: 'Full name, 1 to 100 characters once trimmed of white space and invisible characters at the ends, with a visible character, without control characters or line separators.', example: 'Anna Nowak')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Imię i nazwisko są wymagane.'),
            new Assert\Type('string', message: 'Imię i nazwisko są wymagane.'),
            new Assert\NotBlank(message: 'Imię i nazwisko są wymagane.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: Contact::MAX_FULL_NAME_LENGTH, maxMessage: 'Imię i nazwisko mogą mieć najwyżej 100 znaków.', charsetMessage: 'Imię i nazwisko zawierają niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Imię i nazwisko zawierają niedozwolone znaki.'),
        ])]
        public mixed $fullName,
        #[OA\Property(type: 'string', description: 'A Polish phone number: 9 digits, optionally after +48; spaces and hyphens are allowed and dropped. The order keeps +48 and the 9 digits.', example: '600 100 200')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Numer telefonu jest wymagany.'),
            new Assert\Type('string', message: 'Podaj 9-cyfrowy numer telefonu.'),
            new TextCharacters(message: 'Podaj 9-cyfrowy numer telefonu.'),
            new Assert\NotBlank(message: 'Numer telefonu jest wymagany.', normalizer: [Text::class, 'normalize']),
            new Assert\Regex(pattern: PlaceGuestOrderRequest::PHONE_PATTERN, message: 'Podaj 9-cyfrowy numer telefonu.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $phone,
        #[OA\Property(type: 'string', nullable: true, maxLength: ShippingAddress::MAX_STREET_LENGTH, description: 'Required for a courier order, `null` for an order to a pickup point. Street and number, 1 to 100 characters once trimmed, with a visible character, without control characters or line separators.', example: 'ul. Długa 5/3')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Ulica i numer są wymagane.'),
            new Assert\NotBlank(message: 'Ulica i numer są wymagane.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: ShippingAddress::MAX_STREET_LENGTH, maxMessage: 'Ulica i numer mogą mieć najwyżej 100 znaków.', charsetMessage: 'Ulica i numer zawierają niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Ulica i numer zawierają niedozwolone znaki.'),
        ])]
        public mixed $street,
        #[OA\Property(type: 'string', nullable: true, description: 'Required for a courier order, `null` for an order to a pickup point. Polish postal code NN-NNN.', example: '00-950')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Podaj kod pocztowy w formacie 00-000.'),
            new TextCharacters(message: 'Podaj kod pocztowy w formacie 00-000.'),
            new Assert\NotBlank(message: 'Kod pocztowy jest wymagany.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Regex(pattern: PlaceGuestOrderRequest::POSTAL_CODE_PATTERN, message: 'Podaj kod pocztowy w formacie 00-000.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $postalCode,
        #[OA\Property(type: 'string', nullable: true, maxLength: ShippingAddress::MAX_CITY_LENGTH, description: 'Required for a courier order, `null` for an order to a pickup point. City, 1 to 60 characters once trimmed, with a visible character, without control characters or line separators. The country is always Poland.', example: 'Warszawa')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Miejscowość jest wymagana.'),
            new Assert\NotBlank(message: 'Miejscowość jest wymagana.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: ShippingAddress::MAX_CITY_LENGTH, maxMessage: 'Miejscowość może mieć najwyżej 60 znaków.', charsetMessage: 'Miejscowość zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Miejscowość zawiera niedozwolone znaki.'),
        ])]
        public mixed $city,
        #[OA\Property(type: 'string', format: 'uuid', nullable: true, description: 'Another pickup point for an order to a pickup point (`id` from GET /api/v1/admin/pickup-points), a UUID in any letter case; `null` keeps the point of the order. A courier order takes `null`. An unknown point is a 422.')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Wybierz dostępny punkt odbioru.'),
            new Assert\NotBlank(message: 'Wybierz dostępny punkt odbioru.', allowNull: true),
            new Assert\Regex(pattern: PlaceGuestOrderRequest::CART_ID_PATTERN, message: 'Wybierz dostępny punkt odbioru.'),
        ])]
        public mixed $pickupPointId,
        #[OA\Property(
            type: 'object',
            nullable: true,
            description: 'The details for the invoice, by the rules of the placement; `null` for none (the invoice then names the contact and the shipping address as a person). Required for an order to a pickup point. Each invalid field is a violation at `billingDetails.<field>`.',
            required: ['type', 'name', 'street', 'postalCode', 'city'],
            properties: [
                new OA\Property(property: 'type', type: 'string', enum: [BillingDetails::COMPANY, BillingDetails::PERSON], description: 'A company (with a NIP) or a person (without one).'),
                new OA\Property(property: 'name', type: 'string', maxLength: BillingDetails::MAX_NAME_LENGTH, description: 'The name of the company or the full name of the person, 1 to 200 characters once trimmed by the rule of texts.', example: 'Firma Żółw sp. z o.o.'),
                new OA\Property(property: 'nip', type: 'string', nullable: true, description: 'The NIP of a company: 10 digits beginning with a tax office code (no 0 first, not 00 after it) with a valid checksum, spaces and hyphens allowed and dropped; required for a company, none for a person.', example: '526-025-02-74'),
                new OA\Property(property: 'street', type: 'string', maxLength: ShippingAddress::MAX_STREET_LENGTH, description: 'Street and number, by the rules of the shipping address.', example: 'ul. Długa 5/3'),
                new OA\Property(property: 'postalCode', type: 'string', description: 'Polish postal code NN-NNN.', example: '00-950'),
                new OA\Property(property: 'city', type: 'string', maxLength: ShippingAddress::MAX_CITY_LENGTH, description: 'City in Poland, by the rules of the shipping address.', example: 'Warszawa'),
            ],
        )]
        #[BillingDetailsFormat]
        public mixed $billingDetails,
    ) {
    }
}
