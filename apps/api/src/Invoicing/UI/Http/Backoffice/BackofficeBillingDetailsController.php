<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Backoffice;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Invoicing\Application\Query\BillingDetailsNotFound;
use App\Invoicing\Application\Query\BillingDetailsView;
use App\Invoicing\Application\Query\GetBillingDetails;
use App\Invoicing\UI\Http\BillingDetailsResponse;
use App\Shared\Domain\Text;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The remembered billing details of a customer for its card in the panel (docs/features/admin-features/spec.md,
 * "Klienci"): the current ones of the account, not the copies in its orders and invoices. Under
 * `customers.view`. The response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class BackofficeBillingDetailsController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/customers/{customerId}/billing-details', name: 'invoicing_backoffice_customer_billing_details', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::CUSTOMERS_VIEW)]
    public function __invoke(string $customerId): JsonResponse
    {
        // An id no account can have is not found without a query, like the card of the customer.
        if ('' === $customerId || mb_strlen($customerId) > InvoiceListQuery::MAX_CUSTOMER_ID_LENGTH || Text::hasForbiddenCharacters($customerId)) {
            throw new BillingDetailsNotFound();
        }
        $view = $this->handle(new GetBillingDetails($customerId));
        \assert($view instanceof BillingDetailsView);

        return new JsonResponse(BillingDetailsResponse::of($view));
    }
}
