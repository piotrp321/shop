<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

use App\DemoData\Accounts\Person;
use App\DemoData\Random\Prng;
use App\Ordering\Domain\BillingDetails;

/**
 * The companies that buy: about 10% of the customer accounts (every order of such an account has the same company) and
 * about 10% of the orders of guests (a company of its own for each). The share is an assumption of the demo, not market
 * data. A company has a name of a small dictionary, a NIP with a valid checksum and a tax office code (D12) and an address in the city of the
 * person of the account or the guest, and passes the rules of BillingDetails. The draws have streams of their own, so
 * the persons, accounts, orders and deliveries are as they were without them.
 */
final readonly class CompanyBuyers
{
    /** The stream of the draw of a customer account (the part is its number). */
    public const string ACCOUNT_STREAM = 'account-company';
    /** The stream of the draw of the order of a guest (the part is the index of the order). */
    public const string GUEST_STREAM = 'guest-company';
    public const float SHARE = 0.10;
    private const array KINDS = ['Zakład', 'Pracownia', 'Hurtownia', 'Studio', 'Przedsiębiorstwo', 'Biuro', 'Centrum', 'Sklep'];
    private const array WORDS = ['Bursztyn', 'Kamień', 'Lipa', 'Orzeł', 'Horyzont', 'Zenit', 'Wisła', 'Dąb', 'Jantar', 'Tęcza', 'Meridian', 'Zefir', 'Kompas', 'Grot', 'Szafir', 'Mozaika'];
    private const array FORMS = ['sp. z o.o.', 'sp. j.', 'S.A.', 's.c.', 'sp. k.'];
    private const array STREETS = ['ul. Przemysłowa', 'ul. Handlowa', 'ul. Fabryczna', 'ul. Targowa', 'ul. Magazynowa', 'ul. Lipowa', 'ul. Długa', 'al. Jana Pawła II'];
    private const array WEIGHTS = [6, 5, 7, 2, 3, 4, 5, 6, 7];

    public function __construct(private string $namespace)
    {
    }

    /**
     * @return array{type: string, name: string, nip: string, street: string, postalCode: string, city: string}|null
     */
    public function ofAccount(int $customer, Person $person): ?array
    {
        return $this->draw(Prng::forPart($this->namespace, self::ACCOUNT_STREAM, $customer), $person);
    }

    /**
     * @return array{type: string, name: string, nip: string, street: string, postalCode: string, city: string}|null
     */
    public function ofGuest(int $orderIndex, Person $person): ?array
    {
        return $this->draw(Prng::forPart($this->namespace, self::GUEST_STREAM, $orderIndex), $person);
    }

    /**
     * @return array{type: string, name: string, nip: string, street: string, postalCode: string, city: string}|null
     */
    private function draw(Prng $prng, Person $person): ?array
    {
        if (!$prng->chance(self::SHARE)) {
            return null;
        }
        $name = \sprintf('%s %s %s', $prng->pick(self::KINDS), $prng->pick(self::WORDS), $prng->pick(self::FORMS));
        $street = \sprintf('%s %d', $prng->pick(self::STREETS), $prng->int(1, 120));
        $details = BillingDetails::of(BillingDetails::COMPANY, $name, $this->nip($prng), $street, $person->postalCode, $person->city);

        return [
            'type' => $details->type(),
            'name' => $details->name(),
            'nip' => $details->nip() ?? throw new \LogicException('A company has a NIP.'),
            'street' => $details->street(),
            'postalCode' => $details->postalCode(),
            'city' => $details->city(),
        ];
    }

    /**
     * Nine digits and the checksum of D12; a sum that has no digit (10) and a number without the code of a tax office
     * the KSeF accepts (00 after the first digit, refused by BillingDetails) are drawn again.
     */
    private function nip(Prng $prng): string
    {
        while (true) {
            $digits = (string) $prng->int(100_000_000, 999_999_999);
            if ('00' === substr($digits, 1, 2)) {
                continue;
            }
            $sum = 0;
            foreach (self::WEIGHTS as $position => $weight) {
                $sum += $weight * (int) $digits[$position];
            }
            if (10 !== $sum % 11) {
                return $digits.($sum % 11);
            }
        }
    }
}
