<?php

declare(strict_types=1);

namespace App\DemoData\Accounts;

use App\DemoData\Identity\DemoUuid;
use App\DemoData\Identity\StaffPlan;
use App\DemoData\Identity\StaffProfile;
use App\DemoData\Random\Prng;

/**
 * The generated people and accounts (spec: "Klienci", "Pracownicy", "Konta w Keycloak"). A person is a pure function of
 * the seed, the dictionaries and its key (the kind and the number): it draws from a stream of its own (`person:<kind>`,
 * number), so it does not depend on the number of accounts, and an order can ask for the person of one customer.
 *
 * The id of an account is UUID v5 of `customer:<fingerprint>:<n>` or `staff:<fingerprint>:<n>` in the namespace of the
 * seed: the fingerprint changes with the dictionaries of the people and the rule of the roles, so the same id always
 * means the same person and role, and the orders and the history compute it with the same function. Numbers start at 1.
 */
final readonly class AccountGenerator
{
    /** The domains reserved for examples (RFC 2606): no mail of the demo can reach a real person. */
    public const array EMAIL_DOMAINS = ['example.com', 'example.net', 'example.org'];
    /** Prefixes of Polish mobile numbers. */
    private const array MOBILE_PREFIXES = ['50', '51', '53', '57', '60', '66', '69', '72', '73', '78', '79', '88'];
    private const int MAX_BUILDING = 120;
    private const int MAX_FLAT = 80;
    private const float FLAT_SHARE = 0.5;
    /**
     * The share of the customers with two or three addresses (spec: "Klienci"), the others have one. A customer with one
     * order, or whose orders all fall on one address, saves one, so about 15% of the address books hold more.
     */
    private const float MORE_ADDRESSES_SHARE = 0.35;

    private StaffUsernames $staffLogins;
    private StaffPlan $plan;

    public function __construct(
        private string $namespace,
        private PersonDictionaries $people,
    ) {
        $this->staffLogins = new StaffUsernames();
        $this->plan = new StaffPlan($namespace);
    }

    public function plan(): StaffPlan
    {
        return $this->plan;
    }

    public function staffProfile(int $number): StaffProfile
    {
        return $this->plan->of(self::checked($number));
    }

    public function fingerprint(): string
    {
        return $this->people->fingerprint();
    }

    public function customerId(int $number): string
    {
        return DemoUuid::v5($this->namespace, 'customer:'.$this->fingerprint().':'.self::checked($number));
    }

    public function staffId(int $number): string
    {
        return DemoUuid::v5($this->namespace, 'staff:'.$this->people->staffFingerprint().':'.self::checked($number));
    }

    /**
     * A customer of the realm shop: the e-mail address `<first>.<last>.<n>@example.(com|net|org)` is the username.
     */
    public function customer(int $number): GeneratedAccount
    {
        $person = $this->person('customer', $number);
        $email = $person->email((string) $number);

        return new GeneratedAccount($this->customerId($number), $number, $email, $email, $person->firstName, $person->lastName, false, $person);
    }

    /**
     * A staff member of the realm backoffice: the username `<first letter>.<last>` (the number of the occurrence after it
     * from the second one), no e-mail address, no realm role, enabled as the plan says. The access is the assignments
     * of the plan (StaffPlan), not of Keycloak.
     */
    public function staff(int $number): GeneratedAccount
    {
        $person = $this->person('staff', $number);

        return new GeneratedAccount($this->staffId($number), $number, $this->staffUsername($number), null, $person->firstName, $person->lastName, $this->plan->of($number)->active, $person);
    }

    /**
     * The usernames are unique among the staff: the first holder of `a.kowalski` keeps it, the next ones get `a.kowalski2`,
     * `a.kowalski3` (a surname has no digits, so a suffix never meets another login). Computed in the order of the numbers.
     */
    private function staffUsername(int $number): string
    {
        return $this->staffLogins->usernameOf($number, function (int $n): string {
            $person = $this->person('staff', $n);

            return substr(Transliteration::login($person->firstName), 0, 1).'.'.Transliteration::login($person->lastName);
        });
    }

    /**
     * The person of a key: `customer` and `staff` for the accounts, `guest` for the guests of the orders.
     */
    public function person(string $kind, int $number): Person
    {
        $prng = Prng::forPart($this->namespace, 'person:'.$kind, self::checked($number));

        $female = $prng->chance($this->people->femaleShare());
        $firstName = $this->people->firstNames($female)->pick($prng);
        $lastName = $this->people->surnames($female)->pick($prng);
        $domain = $prng->pick(self::EMAIL_DOMAINS);
        $phone = '+48'.$prng->pick(self::MOBILE_PREFIXES).str_pad((string) $prng->int(0, 9_999_999), 7, '0', \STR_PAD_LEFT);

        [$address, $postalCode, $city] = $this->address($prng);

        return new Person(
            $firstName,
            $lastName,
            $female,
            Transliteration::login($firstName).'.'.Transliteration::login($lastName),
            $domain,
            $phone,
            $address,
            $postalCode,
            $city,
        );
    }

    /**
     * The addresses a customer ships to, a pure function of the seed and the number: the address of its person first,
     * and for about 35% of the customers one or two more, each drawn from a stream of its own (`address:customer:<k>`).
     * `$person` is the person of that number when the caller has already drawn it.
     *
     * @return non-empty-list<array{street: string, postalCode: string, city: string}>
     */
    public function customerAddresses(int $number, ?Person $person = null): array
    {
        $person ??= $this->person('customer', $number);
        $addresses = [['street' => $person->street, 'postalCode' => $person->postalCode, 'city' => $person->city]];
        $prng = Prng::forPart($this->namespace, 'addresses:customer', $number);
        $count = $prng->chance(self::MORE_ADDRESSES_SHARE) ? $prng->int(2, 3) : 1;
        for ($k = 1; $k < $count; ++$k) {
            [$street, $postalCode, $city] = $this->address(Prng::forPart($this->namespace, 'address:customer:'.$k, $number));
            $addresses[] = ['street' => $street, 'postalCode' => $postalCode, 'city' => $city];
        }

        return $addresses;
    }

    /**
     * An address in Poland: the street with the number, a postal code of the city, the city.
     *
     * @return array{string, string, string}
     */
    private function address(Prng $prng): array
    {
        $city = $this->people->cities()[$this->people->cityWeights()->pickIndex($prng)];
        $postalCode = $prng->pick($city['postalCodes']);
        $street = $prng->pick($this->people->streets());
        // Low building numbers are the likelier ones; about half of the addresses have a flat.
        $building = min($prng->int(1, self::MAX_BUILDING), $prng->int(1, self::MAX_BUILDING));
        $flat = $prng->int(1, self::MAX_FLAT);
        $address = $street.' '.$building.($prng->chance(self::FLAT_SHARE) ? '/'.$flat : '');

        return [$address, $postalCode, $city['name']];
    }

    private static function checked(int $number): int
    {
        if ($number < 1) {
            throw new \InvalidArgumentException('The number of a generated account or person starts at 1.');
        }

        return $number;
    }
}
