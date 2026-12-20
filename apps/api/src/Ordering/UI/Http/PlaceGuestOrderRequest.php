<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\DiscountCodeText;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderLine;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\UI\Http\Validation\BillingDetailsFormat;
use App\Ordering\UI\Http\Validation\ExpectedLinesFormat;
use App\Ordering\UI\Http\Validation\OrderDestination;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\MailerAcceptsEmail;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/orders: the guest cart, the email, then the same fields with the same rules as
 * PlaceCustomerOrderRequest. Unknown keys are ignored: the lines, quantities and prices of the order never come from
 * the body (`expectedLines` is only compared with the cart). Every
 * key but `discountCode` is required: the serializer gives `null` for a missing key (the properties are `mixed`). The values are taken
 * as JSON gives them and validated, never cast. The constraints of a field run in order up to the first violation,
 * so a field gives at most one, in Polish; the domain checks the same rules again. The texts follow the rule of texts
 * (App\Shared\Domain\Text): a character it forbids is looked for in the value as it came (before the trim), the ends
 * lose white space and invisible characters, and a text without a visible character is missing. A field with
 * a format (email, phone, postal code) answers a forbidden character with the message of its format.
 */
#[OA\Schema(description: 'The guest cart, the contact and the address of an order, the total and the lines the guest saw, the delivery method chosen and the discount code applied.', required: ['cartId', 'email', 'fullName', 'phone', 'expectedTotalGross', 'deliveryMethodId', 'expectedLines'])]
final readonly class PlaceGuestOrderRequest
{
    /**
     * The format of a cart id of Cart (CartId): 8-4-4-4-12 hex digits in any letter case, of any version and variant.
     * A strict UUID check would refuse ids Cart takes (and give several violations for one value); an id of this
     * format without a cart is a 404, like an unknown cart.
     */
    public const string CART_ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di';

    /**
     * 9 digits, optionally after +48, with any spaces and hyphens: what Contact accepts once it drops them.
     */
    public const string PHONE_PATTERN = '/^[ -]*(?:\+[ -]*4[ -]*8)?(?:[ -]*[0-9]){9}[ -]*$/D';
    public const string POSTAL_CODE_PATTERN = '/^[0-9]{2}-[0-9]{3}$/D';

    /** The description of `billingDetails`, the same in both order requests. */
    public const string BILLING_DETAILS_DESCRIPTION = 'Other details for the invoice than the contact and the shipping address (docs/features/invoicing/spec.md, D2), optional: a missing key or `null` is none, and the invoice names the contact and the address as a person. Each invalid field is a violation at `billingDetails.<field>`; a value that is no object is one at `billingDetails`. Part of the request fingerprint only when given.';

    /** The description of `expectedLines`, the same in both order requests. */
    public const string EXPECTED_LINES_DESCRIPTION = 'The lines of the summary the customer saw in the checkout: `variantId` and `quantity` of every line of the cart, in any order. Only compared with the lines of the cart, which the order is placed from: other lines or quantities are a 409 `cart-changed`, also at the same total. Required: a request without it (a checkout from before the list) is a 422 asking to refresh the page. 1 to 50 lines, each variant once (without letter case), 1 to 99 units.';

    public function __construct(
        #[OA\Property(type: 'string', format: 'uuid', description: 'Id of the guest cart: a UUID, 8-4-4-4-12 hex digits in any letter case. An unknown, expired or merged cart, or the id of a customer cart, is a 404.')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Identyfikator koszyka jest wymagany.'),
            new Assert\Type('string', message: 'Identyfikator koszyka musi być UUID.'),
            new Assert\NotBlank(message: 'Identyfikator koszyka musi być UUID.'),
            new Assert\Regex(pattern: self::CART_ID_PATTERN, message: 'Identyfikator koszyka musi być UUID.'),
        ])]
        public mixed $cartId,
        #[OA\Property(type: 'string', format: 'email', maxLength: EmailAddress::MAX_LENGTH, description: 'Email address the order is confirmed to, at most 254 characters once trimmed of white space and invisible characters at the ends, without control characters or line separators, one the mailer accepts (no empty part between dots). The order keeps it trimmed, in its letter case.', example: 'anna.nowak@example.com')]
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
        #[OA\Property(type: 'string', description: 'A Polish phone number: 9 digits, optionally after +48; spaces and hyphens are allowed and dropped, white space and invisible characters at the ends are trimmed, control characters and line separators are refused. The order keeps +48 and the 9 digits.', example: '600 100 200')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Numer telefonu jest wymagany.'),
            new Assert\Type('string', message: 'Podaj 9-cyfrowy numer telefonu.'),
            new TextCharacters(message: 'Podaj 9-cyfrowy numer telefonu.'),
            new Assert\NotBlank(message: 'Numer telefonu jest wymagany.', normalizer: [Text::class, 'normalize']),
            new Assert\Regex(pattern: self::PHONE_PATTERN, message: 'Podaj 9-cyfrowy numer telefonu.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $phone,
        #[OA\Property(type: 'string', nullable: true, maxLength: ShippingAddress::MAX_STREET_LENGTH, description: 'Required for a courier method, none (`null` or no key) for a pickup point. Street and number, 1 to 100 characters once trimmed of white space and invisible characters at the ends, with a visible character, without control characters or line separators.', example: 'ul. Długa 5/3')]
        #[Assert\Sequentially([
            new Assert\Callback([OrderDestination::class, 'address']),
            new Assert\Type('string', message: 'Ulica i numer są wymagane.'),
            new Assert\NotBlank(message: 'Ulica i numer są wymagane.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: ShippingAddress::MAX_STREET_LENGTH, maxMessage: 'Ulica i numer mogą mieć najwyżej 100 znaków.', charsetMessage: 'Ulica i numer zawierają niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Ulica i numer zawierają niedozwolone znaki.'),
        ])]
        public mixed $street,
        #[OA\Property(type: 'string', nullable: true, description: 'Required for a courier method, none for a pickup point. Polish postal code NN-NNN, without control characters or line separators; white space and invisible characters at the ends are trimmed.', example: '00-950')]
        #[Assert\Sequentially([
            new Assert\Callback([OrderDestination::class, 'address']),
            new Assert\Type('string', message: 'Podaj kod pocztowy w formacie 00-000.'),
            new TextCharacters(message: 'Podaj kod pocztowy w formacie 00-000.'),
            new Assert\NotBlank(message: 'Kod pocztowy jest wymagany.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Regex(pattern: self::POSTAL_CODE_PATTERN, message: 'Podaj kod pocztowy w formacie 00-000.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $postalCode,
        #[OA\Property(type: 'string', nullable: true, maxLength: ShippingAddress::MAX_CITY_LENGTH, description: 'Required for a courier method, none for a pickup point. City, 1 to 60 characters once trimmed of white space and invisible characters at the ends, with a visible character, without control characters or line separators. The country is always Poland.', example: 'Warszawa')]
        #[Assert\Sequentially([
            new Assert\Callback([OrderDestination::class, 'address']),
            new Assert\Type('string', message: 'Miejscowość jest wymagana.'),
            new Assert\NotBlank(message: 'Miejscowość jest wymagana.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: ShippingAddress::MAX_CITY_LENGTH, maxMessage: 'Miejscowość może mieć najwyżej 60 znaków.', charsetMessage: 'Miejscowość zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Miejscowość zawiera niedozwolone znaki.'),
        ])]
        public mixed $city,
        #[OA\Property(type: 'integer', minimum: 0, description: 'The gross total the guest saw, in grosze, with the delivery: `totalGross` of the chosen option of `delivery.options` of the cart. Only compared with the total the API computes; another one is a 409.', example: 39998)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Kwota zamówienia jest wymagana.'),
            new Assert\Type('integer', message: 'Kwota zamówienia musi być liczbą całkowitą.'),
            new Assert\PositiveOrZero(message: 'Kwota zamówienia nie może być ujemna.'),
        ])]
        public mixed $expectedTotalGross,
        #[OA\Property(type: 'string', format: 'uuid', description: 'Id of the delivery method the guest chose in the checkout (`methodId` of an option of `delivery.options` of the cart): a UUID in any letter case. Required: a request without it (a checkout from before the delivery) is a 422 asking to refresh the page. A method that is unknown or no longer active is a 409 `delivery-method-unavailable`; its cost is part of the total compared with `expectedTotalGross`.')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Kasa została zaktualizowana. Odśwież stronę i wybierz sposób dostawy.'),
            new Assert\Type('string', message: 'Nieprawidłowy sposób dostawy. Odśwież stronę i wybierz go ponownie.'),
            new Assert\NotBlank(message: 'Nieprawidłowy sposób dostawy. Odśwież stronę i wybierz go ponownie.'),
            new Assert\Regex(pattern: self::CART_ID_PATTERN, message: 'Nieprawidłowy sposób dostawy. Odśwież stronę i wybierz go ponownie.'),
        ])]
        public mixed $deliveryMethodId,
        #[OA\Property(
            type: 'array',
            minItems: 1,
            maxItems: Order::MAX_LINES,
            description: self::EXPECTED_LINES_DESCRIPTION,
            items: new OA\Items(type: 'object', required: ['variantId', 'quantity'], properties: [
                new OA\Property(property: 'variantId', type: 'string', format: 'uuid', description: 'Id of the variant of a line of the summary (`variantId` of a line of the cart): a UUID in any letter case.'),
                new OA\Property(property: 'quantity', type: 'integer', minimum: 1, maximum: OrderLine::MAX_QUANTITY, description: 'The units of the line the summary showed (`quantity` of the line of the cart).'),
            ]),
        )]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Kasa została zaktualizowana. Odśwież stronę.'),
            new ExpectedLinesFormat(),
        ])]
        public mixed $expectedLines,
        #[OA\Property(type: 'string', nullable: true, maxLength: DiscountCodeText::MAX_LENGTH, description: 'The discount code the customer applied in the checkout, optional: a missing key, `null`, an empty text or one of white space only is no code. Compared without letter case. A code that gives no discount is a 409 with its own `type`; the order is not placed.', example: 'WITAJ10')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Kod rabatowy musi być tekstem.'),
            new Assert\Length(max: DiscountCodeText::MAX_LENGTH, maxMessage: 'Kod rabatowy może mieć najwyżej 64 znaki.'),
        ])]
        public mixed $discountCode = null,
        #[OA\Property(
            type: 'object',
            nullable: true,
            description: self::BILLING_DETAILS_DESCRIPTION,
            required: ['type', 'name', 'street', 'postalCode', 'city'],
            properties: [
                new OA\Property(property: 'type', type: 'string', enum: [BillingDetails::COMPANY, BillingDetails::PERSON], description: 'A company (with a NIP) or a person (without one).'),
                new OA\Property(property: 'name', type: 'string', maxLength: BillingDetails::MAX_NAME_LENGTH, description: 'The name of the company or the full name of the person, 1 to 200 characters once trimmed by the rule of texts.', example: 'Firma Żółw sp. z o.o.'),
                new OA\Property(property: 'nip', type: 'string', nullable: true, description: 'The NIP of a company: 10 digits beginning with a tax office code (no 0 first, not 00 after it) with a valid checksum, spaces and hyphens allowed and dropped; required for a company, none (`null`, empty or no key) for a person.', example: '526-025-02-74'),
                new OA\Property(property: 'street', type: 'string', maxLength: ShippingAddress::MAX_STREET_LENGTH, description: 'Street and number, by the rules of the shipping address.', example: 'ul. Długa 5/3'),
                new OA\Property(property: 'postalCode', type: 'string', description: 'Polish postal code NN-NNN, by the rules of the shipping address.', example: '00-950'),
                new OA\Property(property: 'city', type: 'string', maxLength: ShippingAddress::MAX_CITY_LENGTH, description: 'City in Poland, by the rules of the shipping address.', example: 'Warszawa'),
            ],
        )]
        #[BillingDetailsFormat]
        #[Assert\Callback([OrderDestination::class, 'billingDetails'])]
        public mixed $billingDetails = null,
        #[OA\Property(type: 'string', format: 'uuid', nullable: true, description: 'The pickup point chosen for a method of the kind `pickup_point` (`id` from GET /api/v1/pickup-points): a UUID in any letter case. Required for such a method, with `billingDetails` and without the address; none (`null` or no key) for a courier method. A point that is unknown, or one with a courier method, is a 422. Part of the request fingerprint only when given.')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Wybierz dostępny punkt odbioru.'),
            new Assert\NotBlank(message: 'Wybierz dostępny punkt odbioru.', allowNull: true),
            new Assert\Regex(pattern: self::CART_ID_PATTERN, message: 'Wybierz dostępny punkt odbioru.'),
        ])]
        public mixed $pickupPointId = null,
    ) {
    }
}
