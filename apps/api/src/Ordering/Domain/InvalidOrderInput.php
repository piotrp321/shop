<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * Data of an order that breaks a rule of its value objects. The API checks the same rules first (with the same
 * messages); the domain keeps them anyway. The message never contains the submitted value.
 */
final class InvalidOrderInput extends \DomainException implements InvalidInput
{
    public static function discountCodeTooLong(): self
    {
        return new self(\sprintf('Kod rabatowy może mieć najwyżej %d znaki.', DiscountCodeText::MAX_LENGTH));
    }

    public static function email(): self
    {
        return new self('Podaj poprawny adres e-mail.');
    }

    public static function fullNameMissing(): self
    {
        return new self('Imię i nazwisko są wymagane.');
    }

    public static function fullNameTooLong(): self
    {
        return new self(\sprintf('Imię i nazwisko mogą mieć najwyżej %d znaków.', Contact::MAX_FULL_NAME_LENGTH));
    }

    public static function fullNameCharacters(): self
    {
        return new self('Imię i nazwisko zawierają niedozwolone znaki.');
    }

    public static function phone(): self
    {
        return new self('Podaj 9-cyfrowy numer telefonu.');
    }

    public static function streetMissing(): self
    {
        return new self('Ulica i numer są wymagane.');
    }

    public static function streetTooLong(): self
    {
        return new self(\sprintf('Ulica i numer mogą mieć najwyżej %d znaków.', ShippingAddress::MAX_STREET_LENGTH));
    }

    public static function streetCharacters(): self
    {
        return new self('Ulica i numer zawierają niedozwolone znaki.');
    }

    public static function postalCodeMissing(): self
    {
        return new self('Kod pocztowy jest wymagany.');
    }

    public static function postalCode(): self
    {
        return new self('Podaj kod pocztowy w formacie 00-000.');
    }

    public static function cityMissing(): self
    {
        return new self('Miejscowość jest wymagana.');
    }

    public static function cityTooLong(): self
    {
        return new self(\sprintf('Miejscowość może mieć najwyżej %d znaków.', ShippingAddress::MAX_CITY_LENGTH));
    }

    public static function cityCharacters(): self
    {
        return new self('Miejscowość zawiera niedozwolone znaki.');
    }

    public static function deliveryMethod(): self
    {
        return new self('Nieprawidłowy sposób dostawy. Odśwież stronę i wybierz go ponownie.');
    }

    public static function addressWithPickupPoint(): self
    {
        return new self('Przy odbiorze w punkcie nie podawaj adresu dostawy.');
    }

    public static function deliveryKind(): self
    {
        return new self('Wybrany sposób dostawy wymaga innego miejsca dostawy. Odśwież stronę i wybierz go ponownie.');
    }

    public static function pickupPoint(): self
    {
        return new self('Wybierz dostępny punkt odbioru.');
    }

    public static function billingForPickupPoint(): self
    {
        return new self('Przy odbiorze w punkcie podaj dane do faktury.');
    }

    public static function expectedLines(): self
    {
        return new self('Nieprawidłowa lista pozycji zamówienia. Odśwież stronę.');
    }

    public static function idempotencyKey(): self
    {
        return new self('Nieprawidłowy klucz żądania.');
    }

    public static function trackingNumber(): self
    {
        return new self('Numer przesyłki może mieć 1–40 znaków: litery bez polskich znaków, cyfry i myślniki.');
    }

    public static function restockQuantity(): self
    {
        return new self('Podaj liczbę sztuk od 0 do zwróconej ilości.');
    }

    public static function restockVariant(): self
    {
        return new self('Ten wariant nie należy do zamówienia.');
    }

    public static function noteMissing(): self
    {
        return new self('Notatka jest wymagana.');
    }

    public static function noteTooLong(): self
    {
        return new self(\sprintf('Notatka może mieć najwyżej %d znaków.', StaffNote::MAX_LENGTH));
    }

    public static function orderNoteTooLong(): self
    {
        return new self(\sprintf('Notatka może mieć najwyżej %d znaków.', OrderNote::MAX_LENGTH));
    }

    public static function noteCharacters(): self
    {
        return new self('Notatka zawiera niedozwolone znaki.');
    }

    public static function returnRequestKind(): self
    {
        return new self('Wybierz zwrot albo reklamację.');
    }

    public static function returnRequestReason(): self
    {
        return new self('Wybierz powód z listy.');
    }

    public static function complaintReasonMissing(): self
    {
        return new self('Podaj powód reklamacji.');
    }

    public static function returnRequestDescriptionTooLong(): self
    {
        return new self(\sprintf('Opis może mieć najwyżej %d znaków.', ReturnRequest::DESCRIPTION_MAX_LENGTH));
    }

    public static function complaintDescriptionTooShort(): self
    {
        return new self(\sprintf('Opisz problem w co najmniej %d znakach.', ReturnRequest::COMPLAINT_DESCRIPTION_MIN_LENGTH));
    }

    public static function returnRequestDescriptionCharacters(): self
    {
        return new self('Opis zawiera niedozwolone znaki.');
    }

    public static function rejectionReasonMissing(): self
    {
        return new self('Podaj powód odrzucenia.');
    }

    public static function rejectionReasonTooLong(): self
    {
        return new self(\sprintf('Powód odrzucenia może mieć najwyżej %d znaków.', StaffNote::MAX_LENGTH));
    }

    public static function rejectionReasonCharacters(): self
    {
        return new self('Powód odrzucenia zawiera niedozwolone znaki.');
    }
}
