<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\BackofficeCustomerList;
use App\Ordering\Application\Query\BackofficeCustomerSort;
use App\Ordering\Application\Query\InvalidBackofficeCustomerCursor;
use App\Ordering\Application\Query\ListBackofficeCustomers;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The customer list of the panel, from the customer summaries of Ordering. Every response is `private, no-store`
 * (PrivateResponseCacheSubscriber).
 */
final class BackofficeCustomersController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/customers', name: 'ordering_backoffice_customers', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::CUSTOMERS_VIEW)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] BackofficeCustomerListQuery $query = new BackofficeCustomerListQuery()): JsonResponse
    {
        // The validation has accepted only these kinds here.
        $q = \is_string($query->q) ? $query->q : null;
        $sort = \is_string($query->sort) ? BackofficeCustomerSort::from($query->sort) : null;
        $after = \is_string($query->after) ? $query->after : null;

        try {
            /** @var BackofficeCustomerList $list */
            $list = $this->handle(new ListBackofficeCustomers($q, $sort, $after, $query->pageSize() ?? ListBackofficeCustomers::DEFAULT_PER_PAGE));
        } catch (InvalidBackofficeCustomerCursor) {
            // A cursor nobody issued (for this sort) is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(BackofficeCustomerListQuery::BAD_CURSOR, null, [], $query, 'after', $after)]));
        }

        return new JsonResponse(BackofficeCustomerListResponse::of($list));
    }
}
