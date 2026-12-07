<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Application;

use App\Ordering\Application\Query\BillingDetailsView;
use App\Ordering\Application\Query\ValidateBillingDetails;
use App\Ordering\Application\Query\ValidateBillingDetailsHandler;
use App\Ordering\Domain\InvalidBillingDetails;
use PHPUnit\Framework\TestCase;

/**
 * Other modules (Invoicing) take billing details by the rules of the checkout: the same normalisation and the same
 * refusals with the field and a Polish message.
 */
final class ValidateBillingDetailsHandlerTest extends TestCase
{
    public function testValidDetailsComeBackNormalised(): void
    {
        $view = (new ValidateBillingDetailsHandler())(new ValidateBillingDetails('company', '  Firma Żółw  ', '526-025-02-74', 'Długa 2', '00-951', 'Kraków'));

        self::assertEquals(new BillingDetailsView('company', 'Firma Żółw', '5260250274', 'Długa 2', '00-951', 'Kraków'), $view);
    }

    public function testAPersonHasNoNip(): void
    {
        $view = (new ValidateBillingDetailsHandler())(new ValidateBillingDetails('person', 'Jan Kowalski', null, 'Długa 1', '00-950', 'Warszawa'));

        self::assertNull($view->nip);
    }

    public function testRefusedDetailsNameTheirField(): void
    {
        try {
            (new ValidateBillingDetailsHandler())(new ValidateBillingDetails('company', 'Firma', '5260250275', 'Długa 2', '00-951', 'Kraków'));
            self::fail('A NIP with a wrong checksum is refused.');
        } catch (InvalidBillingDetails $refused) {
            self::assertSame('nip', $refused->field);
            self::assertSame('NIP ma niepoprawną sumę kontrolną.', $refused->getMessage());
        }
    }
}
