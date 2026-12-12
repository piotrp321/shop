<?php

declare(strict_types=1);

namespace App\Content\Application\Port;

use App\Content\Application\Demo\DemoContent;

interface DemoContentSource
{
    /**
     * @throws \InvalidArgumentException when the definition or a photo is missing or invalid
     */
    public function load(): DemoContent;
}
