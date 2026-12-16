<?php

declare(strict_types=1);

namespace App\Content\Application\Command;

final readonly class CreateBanner
{
    /**
     * @param string $id the UUID of the new banner, chosen by the caller
     */
    public function __construct(public string $id, public BannerData $banner)
    {
    }
}
