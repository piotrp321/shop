<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Domain;

use App\Inventory\Domain\Warehouse\InvalidWarehouse;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseCode;
use App\Inventory\Domain\Warehouse\WarehouseContact;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WarehouseTest extends TestCase
{
    private const string ID = '0193a000-0000-7000-8000-00000000000a';

    public function testCodeIsKeptInCapitals(): void
    {
        self::assertSame('MAG-01', WarehouseCode::fromString('mag-01')->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badCodes(): iterable
    {
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('A', 21)];
        yield 'space' => ['MAG 1'];
        yield 'polish letter' => ['MAGAZYN-Ł'];
        yield 'line feed at the end' => ["MAG\n"];
    }

    #[DataProvider('badCodes')]
    public function testCodeRefusesWhatBreaksItsRule(string $code): void
    {
        $this->expectException(InvalidWarehouse::class);

        WarehouseCode::fromString($code);
    }

    public function testNameIsTrimmedByTheRuleOfTexts(): void
    {
        self::assertSame('Magazyn Łódź', WarehouseName::fromString("\u{00A0} Magazyn Łódź \u{200B}")->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badNames(): iterable
    {
        yield 'empty' => [''];
        yield 'only white space' => ["\u{00A0} "];
        yield 'too long' => [str_repeat('ż', 101)];
        yield 'NUL' => ["Magazyn\0"];
        yield 'line separator' => ["Magazyn\u{2028}A"];
    }

    #[DataProvider('badNames')]
    public function testNameRefusesWhatBreaksItsRule(string $name): void
    {
        $this->expectException(InvalidWarehouse::class);

        WarehouseName::fromString($name);
    }

    public function testCreatedWarehouseIsAtVersionOne(): void
    {
        $warehouse = $this->warehouse(priority: 10);

        self::assertSame('GLOWNY', $warehouse->code()->toString());
        self::assertSame(10, $warehouse->priority());
        self::assertSame(1, $warehouse->version());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function badPriorities(): iterable
    {
        yield 'zero' => [0];
        yield 'above the limit' => [10_001];
    }

    #[DataProvider('badPriorities')]
    public function testPriorityMustBeInRange(int $priority): void
    {
        $this->expectException(InvalidWarehouse::class);

        $this->warehouse(priority: $priority);
    }

    public function testChangeRaisesTheVersionOnlyWhenSomethingChanges(): void
    {
        $warehouse = $this->warehouse(priority: 10);

        self::assertFalse($warehouse->change(WarehouseName::fromString('Magazyn główny'), 10, WarehouseContact::none()));
        self::assertSame(1, $warehouse->version());
        self::assertTrue($warehouse->change(WarehouseName::fromString('Magazyn Poznań'), 3, WarehouseContact::none()));
        self::assertSame('Magazyn Poznań', $warehouse->name()->toString());
        self::assertSame(3, $warehouse->priority());
        self::assertSame(2, $warehouse->version());
    }

    public function testChangeRefusesABadPriorityAndKeepsTheWarehouse(): void
    {
        $warehouse = $this->warehouse(priority: 10);

        try {
            $warehouse->change(WarehouseName::fromString('Inny'), 0, WarehouseContact::none());
            self::fail('The priority 0 was taken.');
        } catch (InvalidWarehouse) {
        }

        self::assertSame('Magazyn główny', $warehouse->name()->toString());
        self::assertSame(1, $warehouse->version());
    }

    public function testChangingOnlyTheContactRaisesTheVersion(): void
    {
        $warehouse = $this->warehouse(priority: 10);
        $name = WarehouseName::fromString('Magazyn główny');

        self::assertTrue($warehouse->change($name, 10, WarehouseContact::of(city: 'Łódź')));
        self::assertSame('Łódź', $warehouse->contact()->city());
        self::assertSame(2, $warehouse->version());
        self::assertFalse($warehouse->change($name, 10, WarehouseContact::of(city: ' Łódź ')));
        self::assertSame(2, $warehouse->version());
    }

    public function testContactPartsAreTrimmedAndEmptyOnesAreNone(): void
    {
        $contact = WarehouseContact::of("\u{00A0} ul. Długa 5/3 \u{200B}", ' ', '00-950', "\u{3164}", ' Biuro@Sklep.example ', ' +48 (22) 555-01-02 ');

        self::assertSame(['ul. Długa 5/3', null, '00-950', null, 'Biuro@Sklep.example', '+48 (22) 555-01-02'],
            [$contact->street(), $contact->postalCode(), $contact->city(), $contact->contactPerson(), $contact->email(), $contact->phone()]);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function badContacts(): iterable
    {
        yield 'a street over 200' => [['street' => str_repeat('a', 201)]];
        yield 'a postal code over 20' => [['postalCode' => str_repeat('1', 21)]];
        yield 'a city over 100' => [['city' => str_repeat('ł', 101)]];
        yield 'a contact person with a line separator' => [['contactPerson' => "Jan\u{2028}Nowak"]];
        yield 'an e-mail over 254' => [['email' => str_repeat('a', 250).'@b.pl']];
        yield 'an e-mail without a dot in the domain' => [['email' => 'jan@sklep']];
        yield 'an e-mail with a space' => [['email' => 'jan nowak@sklep.pl']];
        yield 'an e-mail with a zero-width space inside' => [['email' => "jan\u{200B}@sklep.pl"]];
        yield 'a phone with letters' => [['phone' => '600 100 abc']];
        yield 'a phone with a full-width digit' => [['phone' => '６００']];
        yield 'a phone over 30' => [['phone' => str_repeat('1', 31)]];
    }

    /**
     * @param array<string, string> $parts
     */
    #[DataProvider('badContacts')]
    public function testContactRefusesWhatBreaksItsRule(array $parts): void
    {
        $this->expectException(InvalidWarehouse::class);

        WarehouseContact::of(...$parts);
    }

    private function warehouse(int $priority): Warehouse
    {
        return Warehouse::create(WarehouseId::fromString(self::ID), WarehouseCode::fromString('GLOWNY'), WarehouseName::fromString('Magazyn główny'), $priority, WarehouseContact::none());
    }
}
