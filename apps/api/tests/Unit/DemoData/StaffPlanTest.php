<?php

declare(strict_types=1);

namespace App\Tests\Unit\DemoData;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\DemoData\Identity\StaffPlan;
use PHPUnit\Framework\TestCase;

final class StaffPlanTest extends TestCase
{
    private const string NAMESPACE = '0d5f5b3e-6a8e-5c35-9d7a-3f1b1a2c4e55';
    private const string OTHER_NAMESPACE = '5b7c1d2e-9f3a-5e4b-8c6d-1a2b3c4d5e66';

    public function testThePlanIsAFunctionOfTheSeedAndTheNumberOnly(): void
    {
        $first = new StaffPlan(self::NAMESPACE);
        $second = new StaffPlan(self::NAMESPACE);
        foreach ([...range(1, 520), 1000, 123_456] as $number) {
            self::assertEquals($first->of($number), $second->of($number));
        }
        self::assertEquals($first->of(7), new StaffPlan(self::NAMESPACE)->of(7), 'the order of the calls does not matter');
        $other = new StaffPlan(self::OTHER_NAMESPACE);
        $different = array_filter(range(1, 500), static fn (int $number): bool => $first->of($number)->active !== $other->of($number)->active);
        self::assertNotSame([], $different, 'the seed moves the extras');
    }

    public function testEveryFiveHundredNumbersHaveTheDepartmentsOfTheCycle(): void
    {
        $plan = new StaffPlan(self::NAMESPACE);
        $departments = array_count_values(array_map(static fn (int $number): string => $plan->of($number)->department, range(1, 500)));

        self::assertSame(['administratorzy' => 5, 'zarząd' => 5, 'finanse' => 15, 'obsługa' => 135, 'magazyny' => 270, 'katalog' => 40, 'marketing' => 30], $departments);
        self::assertSame(range(1, 5), array_values(array_filter(range(1, 500), static fn (int $number): bool => 'administratorzy' === $plan->of($number)->department)));
        self::assertSame($plan->of(1)->department, $plan->of(501)->department, 'the cycle starts again');
        self::assertSame(['Administrator'], $plan->of(1)->roles);
        self::assertTrue($plan->grants(1, StaffPlan::PRICES_CHANGE) && $plan->grants(1, StaffPlan::MODERATE_REVIEWS), 'number 1 can do everything');
    }

    public function testThePlanHasPeopleWithTwoRolesDirectPermissionsAndInactiveAccounts(): void
    {
        $plan = new StaffPlan(self::NAMESPACE);
        $profiles = array_map($plan->of(...), range(1, 500));

        self::assertGreaterThan(10, \count(array_filter($profiles, static fn ($profile): bool => \count($profile->roles) > 1)));
        self::assertGreaterThan(5, \count(array_filter($profiles, static fn ($profile): bool => [] !== $profile->direct)));
        $inactive = \count(array_filter($profiles, static fn ($profile): bool => !$profile->active));
        self::assertGreaterThan(20, $inactive);
        self::assertLessThan(100, $inactive);
        foreach ($profiles as $profile) {
            self::assertSame($profile->roles, array_values(array_unique($profile->roles)));
        }
    }

    public function testTheDirectPermissionsAreClosedSetsOfTheCatalog(): void
    {
        $plan = new StaffPlan(self::NAMESPACE);
        foreach (range(1, 500) as $number) {
            $direct = $plan->of($number)->direct;
            self::assertSame([], PermissionCatalog::unknown($direct));
            self::assertSame([], PermissionCatalog::missing($direct), 'the set of '.$number.' is closed');
        }
    }

    public function testTheRolesAndTheirOperationPermissionsAreThoseOfTheDefaultRoles(): void
    {
        $defaults = [];
        foreach (DefaultStaffRoles::all() as $role) {
            $defaults[$role['name']] = $role['permissions'];
        }
        self::assertEqualsCanonicalizing(StaffPlan::roleNames(), array_keys($defaults));

        $operations = [StaffPlan::PRICES_CHANGE, StaffPlan::FULFIL, StaffPlan::RESTOCK, StaffPlan::CANCEL, StaffPlan::RETURN, StaffPlan::REFUNDS, StaffPlan::MODERATE_REVIEWS];
        foreach (StaffPlan::roleGrants() as $role => $granted) {
            self::assertEqualsCanonicalizing(array_values(array_intersect($operations, $defaults[$role])), $granted, $role);
        }
    }

    public function testTheActorsOfAnOperationHoldItsPermission(): void
    {
        $plan = new StaffPlan(self::NAMESPACE);
        $shippers = $plan->numbersWith(500, [StaffPlan::FULFIL, StaffPlan::RESTOCK]);

        self::assertContains(1, $shippers);
        self::assertGreaterThan(200, \count($shippers));
        self::assertSame([], array_filter($shippers, static fn (int $number): bool => 'zarząd' === $plan->of($number)->department));
        self::assertSame([1], $plan->numbersWith(1, [StaffPlan::MODERATE_REVIEWS]));
    }

    public function testNumbersStartAtOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new StaffPlan(self::NAMESPACE)->of(0);
    }
}
