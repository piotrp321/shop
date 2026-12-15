<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

/**
 * The attribute of OrderVoter (Ordering Infrastructure), the only order decision that depends on its subject: the
 * controllers of the panel ask isGranted() with it and a StaffTransition. Every other decision is a permission of the
 * catalog (PermissionCatalog).
 */
final class BackofficeOrderAttributes
{
    /** Asked with the StaffTransition as the subject. */
    public const string CHANGE_ORDER_STATUS = 'CHANGE_ORDER_STATUS';
}
