<?php

declare(strict_types=1);

namespace App\Content\Application\Port;

use App\Content\Application\Query\HomeProductView;

/**
 * The products of the section of the home page that shows the products on promotion.
 */
interface PromotedProducts
{
    /**
     * The published products in a promotion active now, the newest promotion first.
     *
     * @param positive-int $limit
     *
     * @return list<HomeProductView>
     */
    public function now(int $limit): array;
}
