<?php

declare(strict_types=1);

namespace App\Tests\Unit\DemoData;

use App\DemoData\Orders\StaffNotes;
use PHPUnit\Framework\TestCase;

final class StaffNotesTest extends TestCase
{
    public function testTheNotesAreNotEmptyAndStablePerOrder(): void
    {
        self::assertNotSame('', StaffNotes::cancellation('order-1'));
        self::assertSame(StaffNotes::cancellation('order-1'), StaffNotes::cancellation('order-1'));
        self::assertNotSame('', StaffNotes::refund('order-1'));
    }

    public function testTheNotesVaryAcrossOrders(): void
    {
        $notes = [];
        for ($i = 0; $i < 50; ++$i) {
            $notes[StaffNotes::cancellation('order-'.$i)] = true;
        }

        self::assertGreaterThan(1, \count($notes));
    }
}
