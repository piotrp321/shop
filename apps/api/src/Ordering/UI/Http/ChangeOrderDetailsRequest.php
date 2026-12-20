<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Domain\Contact;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\UI\Http\Validation\BillingDetailsFormat;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\MailerAcceptsEmail;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/orders/{orderId}/details (docs/features/order-edit/spec.md). Every key is required (null
 * where the order has none). The values are taken as JSON gives them and validated, never cast, with the rules and
 * messages of the placement (PlaceGuestOrderRequest); which of the address, the point and the billing details the
 * order takes is the order's rule (InvalidOrderDetails, 422 at the field).
 */
final readonly class ChangeOrderDetailsRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja zamówienia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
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
            new Assert\Regex(pattern: PlaceGuestOrderRequest::PHONE_PATTERN, message: 'Podaj 9-cyfrowy numer telefonu.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $phone,
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Ulica i numer są wymagane.'),
            new Assert\NotBlank(message: 'Ulica i numer są wymagane.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: ShippingAddress::MAX_STREET_LENGTH, maxMessage: 'Ulica i numer mogą mieć najwyżej 100 znaków.', charsetMessage: 'Ulica i numer zawierają niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Ulica i numer zawierają niedozwolone znaki.'),
        ])]
        public mixed $street,
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Podaj kod pocztowy w formacie 00-000.'),
            new TextCharacters(message: 'Podaj kod pocztowy w formacie 00-000.'),
            new Assert\NotBlank(message: 'Kod pocztowy jest wymagany.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Regex(pattern: PlaceGuestOrderRequest::POSTAL_CODE_PATTERN, message: 'Podaj kod pocztowy w formacie 00-000.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $postalCode,
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Miejscowość jest wymagana.'),
            new Assert\NotBlank(message: 'Miejscowość jest wymagana.', allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: ShippingAddress::MAX_CITY_LENGTH, maxMessage: 'Miejscowość może mieć najwyżej 60 znaków.', charsetMessage: 'Miejscowość zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
            new TextCharacters(message: 'Miejscowość zawiera niedozwolone znaki.'),
        ])]
        public mixed $city,
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Wybierz dostępny punkt odbioru.'),
            new Assert\NotBlank(message: 'Wybierz dostępny punkt odbioru.', allowNull: true),
            new Assert\Regex(pattern: PlaceGuestOrderRequest::CART_ID_PATTERN, message: 'Wybierz dostępny punkt odbioru.'),
        ])]
        public mixed $pickupPointId,
        #[BillingDetailsFormat]
        public mixed $billingDetails,
    ) {
    }
}
