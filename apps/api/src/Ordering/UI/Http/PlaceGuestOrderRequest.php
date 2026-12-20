<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\DiscountCodeText;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\UI\Http\Validation\BillingDetailsFormat;
use App\Ordering\UI\Http\Validation\ExpectedLinesFormat;
use App\Ordering\UI\Http\Validation\OrderDestination;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\MailerAcceptsEmail;
use App\Shared\UI\Http\Validation\TextCharacters;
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
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Identyfikator koszyka jest wymagany.'),
            new Assert\Type('string', message: 'Identyfikator koszyka musi być UUID.'),
            new Assert\NotBlank(message: 'Identyfikator koszyka musi być UUID.'),
            new Assert\Regex(pattern: self::CART_ID_PATTERN, message: 'Identyfikator koszyka musi być UUID.'),
        ])]
        public mixed $cartId,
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
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Imię i nazwisko są wymagane.'),
            new Assert\Type('string', message: 'Imię i nazwisko są wymagane.'),
            new Assert\NotBlank(message: 'Imię i nazwisko są wymagane.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: Contact::MAX_FULL_NAME_LENGTH, maxMessage: 'Imię i nazwisko mogą mieć najwyżej 100 znaków.', charsetMessage: 'Imię i nazwisko zawierają niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Imię i nazwisko zawierają niedozwolone znaki.'),
        ])]
        public mixed $fullName,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Numer telefonu jest wymagany.'),
            new Assert\Type('string', message: 'Podaj 9-cyfrowy numer telefonu.'),
            new TextCharacters(message: 'Podaj 9-cyfrowy numer telefonu.'),
            new Assert\NotBlank(message: 'Numer telefonu jest wymagany.', normalizer: [Text::class, 'normalize']),
            new Assert\Regex(pattern: self::PHONE_PATTERN, message: 'Podaj 9-cyfrowy numer telefonu.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $phone,
        #[Assert\Sequentially([
            new Assert\Callback([OrderDestination::class, 'address']),
            new Assert\Type('string', message: 'Ulica i numer są wymagane.'),
            new Assert\NotBlank(message: 'Ulica i numer są wymagane.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: ShippingAddress::MAX_STREET_LENGTH, maxMessage: 'Ulica i numer mogą mieć najwyżej 100 znaków.', charsetMessage: 'Ulica i numer zawierają niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Ulica i numer zawierają niedozwolone znaki.'),
        ])]
        public mixed $street,
        #[Assert\Sequentially([
            new Assert\Callback([OrderDestination::class, 'address']),
            new Assert\Type('string', message: 'Podaj kod pocztowy w formacie 00-000.'),
            new TextCharacters(message: 'Podaj kod pocztowy w formacie 00-000.'),
            new Assert\NotBlank(message: 'Kod pocztowy jest wymagany.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Regex(pattern: self::POSTAL_CODE_PATTERN, message: 'Podaj kod pocztowy w formacie 00-000.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $postalCode,
        #[Assert\Sequentially([
            new Assert\Callback([OrderDestination::class, 'address']),
            new Assert\Type('string', message: 'Miejscowość jest wymagana.'),
            new Assert\NotBlank(message: 'Miejscowość jest wymagana.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: ShippingAddress::MAX_CITY_LENGTH, maxMessage: 'Miejscowość może mieć najwyżej 60 znaków.', charsetMessage: 'Miejscowość zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Miejscowość zawiera niedozwolone znaki.'),
        ])]
        public mixed $city,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Kwota zamówienia jest wymagana.'),
            new Assert\Type('integer', message: 'Kwota zamówienia musi być liczbą całkowitą.'),
            new Assert\PositiveOrZero(message: 'Kwota zamówienia nie może być ujemna.'),
        ])]
        public mixed $expectedTotalGross,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Kasa została zaktualizowana. Odśwież stronę i wybierz sposób dostawy.'),
            new Assert\Type('string', message: 'Nieprawidłowy sposób dostawy. Odśwież stronę i wybierz go ponownie.'),
            new Assert\NotBlank(message: 'Nieprawidłowy sposób dostawy. Odśwież stronę i wybierz go ponownie.'),
            new Assert\Regex(pattern: self::CART_ID_PATTERN, message: 'Nieprawidłowy sposób dostawy. Odśwież stronę i wybierz go ponownie.'),
        ])]
        public mixed $deliveryMethodId,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Kasa została zaktualizowana. Odśwież stronę.'),
            new ExpectedLinesFormat(),
        ])]
        public mixed $expectedLines,
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Kod rabatowy musi być tekstem.'),
            new Assert\Length(max: DiscountCodeText::MAX_LENGTH, maxMessage: 'Kod rabatowy może mieć najwyżej 64 znaki.'),
        ])]
        public mixed $discountCode = null,
        #[BillingDetailsFormat]
        #[Assert\Callback([OrderDestination::class, 'billingDetails'])]
        public mixed $billingDetails = null,
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Wybierz dostępny punkt odbioru.'),
            new Assert\NotBlank(message: 'Wybierz dostępny punkt odbioru.', allowNull: true),
            new Assert\Regex(pattern: self::CART_ID_PATTERN, message: 'Wybierz dostępny punkt odbioru.'),
        ])]
        public mixed $pickupPointId = null,
    ) {
    }
}
