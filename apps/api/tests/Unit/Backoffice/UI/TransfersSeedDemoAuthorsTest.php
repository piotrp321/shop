<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\UI;

use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\UI\Console\TransfersSeedDemoCommand;
use App\Tests\Support\InMemory\InMemoryStaffDirectory;
use PHPUnit\Framework\TestCase;

final class TransfersSeedDemoAuthorsTest extends TestCase
{
    private InMemoryStaffDirectory $staff;

    protected function setUp(): void
    {
        $this->staff = new InMemoryStaffDirectory();
        $this->staff->reset();
    }

    public function testDemoAccountsOfTheComposeRealmAreTheAuthors(): void
    {
        foreach (['admin', 'warehouse', 'marketing'] as $name) {
            $this->account($name, true);
        }

        self::assertSame(
            ['admin' => ['id-admin', 'admin'], 'warehouse' => ['id-warehouse', 'warehouse'], 'marketing' => ['id-marketing', 'marketing']],
            TransfersSeedDemoCommand::authors($this->staff),
        );
    }

    public function testDisabledTestAccountsOfTheClusterRealmAreTheAuthors(): void
    {
        foreach (['test-admin', 'test-warehouse', 'test-marketing'] as $username) {
            $this->account($username, false);
        }

        self::assertSame(
            ['admin' => ['id-test-admin', 'test-admin'], 'warehouse' => ['id-test-warehouse', 'test-warehouse'], 'marketing' => ['id-test-marketing', 'test-marketing']],
            TransfersSeedDemoCommand::authors($this->staff),
        );
    }

    public function testMissingAccountStopsTheSeed(): void
    {
        $this->account('admin', true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('warehouse');
        TransfersSeedDemoCommand::authors($this->staff);
    }

    private function account(string $username, bool $enabled): void
    {
        $this->staff->add(new StaffAccount('id-'.$username, $username, null, null, null, $enabled, false, false, false, false));
    }
}
