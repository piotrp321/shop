<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Invoicing\Application\Command\ChangeBillingDetails;
use App\Invoicing\Application\Command\RemoveBillingDetails;
use App\Invoicing\Application\Query\BillingDetailsView;
use App\Invoicing\Application\Query\GetBillingDetails;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The remembered billing details of the customer of the token (`sub` of the `shop` realm, docs/features/invoicing/
 * spec.md, F4); the owner is never in the path, so the details of another customer cannot be reached. Every response
 * is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class BillingDetailsController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/me/billing-details', name: 'invoicing_billing_details_get', methods: ['GET'])]
    public function get(#[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        $view = $this->handle(new GetBillingDetails($customer->id()));
        \assert($view instanceof BillingDetailsView);

        return new JsonResponse(BillingDetailsResponse::of($view));
    }

    #[Route('/api/v1/me/billing-details', name: 'invoicing_billing_details_change', methods: ['PUT'])]
    public function change(
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        BillingDetailsRequest $details,
    ): JsonResponse {
        // Validated by BillingDetailsBody: strings, and a NIP that is a string or null.
        \assert(\is_string($details->type) && \is_string($details->name) && (null === $details->nip || \is_string($details->nip)) && \is_string($details->street) && \is_string($details->postalCode) && \is_string($details->city));

        $view = $this->commandBus->dispatch(new ChangeBillingDetails($customer->id(), $details->type, $details->name, $details->nip, $details->street, $details->postalCode, $details->city))
            ->last(HandledStamp::class)?->getResult();
        \assert($view instanceof BillingDetailsView);

        return new JsonResponse(BillingDetailsResponse::of($view));
    }

    #[Route('/api/v1/me/billing-details', name: 'invoicing_billing_details_remove', methods: ['DELETE'])]
    public function remove(#[CurrentUser] AuthenticatedCustomer $customer): Response
    {
        $this->commandBus->dispatch(new RemoveBillingDetails($customer->id()));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
