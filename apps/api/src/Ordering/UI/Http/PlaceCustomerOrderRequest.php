<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Domain\Contact;
use App\Ordering\Domain\DiscountCodeText;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\UI\Http\Validation\BillingDetailsFormat;
use App\Ordering\UI\Http\Validation\ExpectedLinesFormat;
use App\Ordering\UI\Http\Validation\OrderDestination;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/me/orders. The email is the one of the token, so the body has none (an `email` key is ignored,
 * like any unknown key: the lines, quantities and prices of the order never come from the body, `expectedLines` is only
 * compared with the cart). Every key but `discountCode` is required: the
 * serializer gives `null` for a missing key (the properties are `mixed`). The values are taken as JSON gives them and
 * validated, never cast. The constraints of a field run in order up to the first violation, so a field gives at most
 * one, in Polish; the domain checks the same rules again. The rules are the same as in PlaceGuestOrderRequest.
 */
final readonly class PlaceCustomerOrderRequest
{
    public function __construct(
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
            new Assert\Regex(pattern: PlaceGuestOrderRequest::PHONE_PATTERN, message: 'Podaj 9-cyfrowy numer telefonu.', normalizer: [Text::class, 'normalize']),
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
            new Assert\Regex(pattern: PlaceGuestOrderRequest::POSTAL_CODE_PATTERN, message: 'Podaj kod pocztowy w formacie 00-000.', normalizer: [Text::class, 'normalize']),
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
            new Assert\Regex(pattern: PlaceGuestOrderRequest::CART_ID_PATTERN, message: 'Nieprawidłowy sposób dostawy. Odśwież stronę i wybierz go ponownie.'),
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
            new Assert\Regex(pattern: PlaceGuestOrderRequest::CART_ID_PATTERN, message: 'Wybierz dostępny punkt odbioru.'),
        ])]
        public mixed $pickupPointId = null,
        #[Assert\Type('bool', message: 'Nieprawidłowa wartość zapisu adresu. Odśwież stronę.')]
        public mixed $saveAddress = false,
    ) {
    }
}
