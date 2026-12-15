<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * What the store does with a banner at a moment: the same rule as {@see Banner::isVisibleAt()}, told apart by the reason
 * of a banner that is not shown.
 */
enum BannerDisplay: string
{
    case Visible = 'visible';
    /** Active, its window of display has not begun. */
    case Scheduled = 'scheduled';
    /** Active, its window of display is over. */
    case Ended = 'ended';
    case Inactive = 'inactive';
}
