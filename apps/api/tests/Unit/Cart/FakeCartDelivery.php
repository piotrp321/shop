<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cart;

use App\Cart\Application\Port\CartDelivery;
use App\Cart\Application\Port\CartDeliveryOption;

/**
 * Delivery as Cart's port sees it: a fixed list of active methods (none by default) and the number of reads.
 */
final class FakeCartDelivery implements CartDelivery
{
    public int $calls = 0;
    /** @var list<CartDeliveryOption> */
    private array $options = [];

    /**
     * @param list<CartDeliveryOption> $options
     */
    public function answers(array $options): self
    {
        $this->options = $options;

        return $this;
    }

    public function methods(): array
    {
        ++$this->calls;

        return $this->options;
    }
}
