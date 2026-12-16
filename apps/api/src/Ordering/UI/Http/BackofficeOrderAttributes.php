<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

/**
 * The attributes of OrderVoter (Ordering Infrastructure), the order decisions that depend on their subject: the
 * controllers of the panel ask isGranted() with them. Every other decision is a permission of the catalog
 * (PermissionCatalog).
 */
final class BackofficeOrderAttributes
{
    /** Asked with the StaffTransition as the subject. */
    public const string CHANGE_ORDER_STATUS = 'CHANGE_ORDER_STATUS';

    /** Asked with the BackofficeOrderView as the subject: whether the staff member may correct its details now. */
    public const string EDIT_ORDER_DETAILS = 'EDIT_ORDER_DETAILS';
}
