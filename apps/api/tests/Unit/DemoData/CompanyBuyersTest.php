<?php

declare(strict_types=1);

namespace App\Tests\Unit\DemoData;

use App\DemoData\Accounts\Person;
use App\DemoData\Orders\CompanyBuyers;
use App\Shared\Domain\Nip;
use PHPUnit\Framework\TestCase;

/**
 * The companies of the generator have a NIP the checkout and the KSeF accept: in 20000 accounts (about 2000 companies)
 * a plain draw of nine digits gives about 20 numbers with 00 after the first digit, which the FA(3) schema refuses.
 */
final class CompanyBuyersTest extends TestCase
{
    public function testEveryCompanyHasANipWithATaxOfficeCodeAndTheChecksum(): void
    {
        $buyers = new CompanyBuyers('0b1c2d3e-0000-4000-8000-000000000000');
        $person = new Person('Ala', 'Nowak', true, 'ala.nowak', 'example.com', '500100100', 'Prosta 1', '00-001', 'Warszawa');
        $companies = 0;
        for ($customer = 1; $customer <= 20_000; ++$customer) {
            $company = $buyers->ofAccount($customer, $person);
            if (null === $company) {
                continue;
            }
            ++$companies;
            self::assertSame($company['nip'], Nip::digits($company['nip']), 'account '.$customer);
        }

        self::assertGreaterThan(1_500, $companies);
    }
}
