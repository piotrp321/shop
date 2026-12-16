<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Backoffice;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Invoicing\Application\Query\BillingDetailsNotFound;
use App\Invoicing\Application\Query\BillingDetailsView;
use App\Invoicing\Application\Query\GetBillingDetails;
use App\Invoicing\UI\Http\BillingDetailsResponse;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
#[Security(name: 'backoffice')]
final class BackofficeBillingDetailsController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/customers/{customerId}/billing-details', name: 'invoicing_backoffice_customer_billing_details', methods: ['GET'])]
    #[OA\Get(
        operationId: 'getCustomerBillingDetails',
        summary: 'Remembered billing details of a customer',
        description: 'The one set of billing details the account keeps (a company with its NIP or a person), written by the last order of the customer with other billing details and by the account. Requires the `customers.view` permission.',
        tags: ['Customers'],
        parameters: [
            new OA\Parameter(name: 'customerId', in: 'path', required: true, description: 'The id of the account of the store (`sub` of its token), as in `customerId` of the customer list.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: InvoiceListQuery::MAX_CUSTOMER_ID_LENGTH)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The details.', content: new OA\JsonContent(ref: new Model(type: BillingDetailsResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `customers.view` permission (problem details).'),
            new ProblemResponse(404, 'The account has no remembered billing details, or the id is none an account can have (problem details with a Polish `detail`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
