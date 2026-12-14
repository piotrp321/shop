<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

/**
 * The attributes of OrderVoter (Ordering Infrastructure), which holds the rule of the roles: the controllers of the
 * panel only know their names and ask isGranted().
 */
final class BackofficeOrderAttributes
{
    public const string VIEW_ORDERS = 'VIEW_ORDERS';
    /** The orders awaiting payment (the queue of the tiles and of the dashboard). */
    public const string VIEW_PENDING_PAYMENTS = 'VIEW_PENDING_PAYMENTS';
    /** Asked with the StaffTransition as the subject. */
    public const string CHANGE_ORDER_STATUS = 'CHANGE_ORDER_STATUS';
    public const string COMPLETE_REFUND = 'COMPLETE_REFUND';
    public const string CHANGE_TRACKING_NUMBER = 'CHANGE_TRACKING_NUMBER';
    public const string RESTOCK_RETURN = 'RESTOCK_RETURN';
    public const string VIEW_CUSTOMERS = 'VIEW_CUSTOMERS';
    public const string EXPORT_ORDERS = 'EXPORT_ORDERS';
    public const string EXPORT_CUSTOMERS = 'EXPORT_CUSTOMERS';
    public const string EXPORT_RETURN_REQUESTS = 'EXPORT_RETURN_REQUESTS';
    public const string VIEW_RETURN_REQUESTS = 'VIEW_RETURN_REQUESTS';
    public const string DECIDE_RETURN_REQUEST = 'DECIDE_RETURN_REQUEST';
    /** The sales report and its export: administrators only. */
    public const string VIEW_SALES = 'VIEW_SALES';
}
