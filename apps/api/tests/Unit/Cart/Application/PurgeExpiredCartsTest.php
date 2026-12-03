<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cart\Application;

use App\Cart\Application\Command\PurgeExpiredCarts;
use PHPUnit\Framework\TestCase;

final class PurgeExpiredCartsTest extends TestCase
{
    public function testABatchSizeBelowOneIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PurgeExpiredCarts(0);
    }
}
