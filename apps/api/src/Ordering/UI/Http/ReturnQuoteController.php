<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\QuoteReturn;
use App\Ordering\Application\Query\ReturnQuote;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\StaffTransition;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The refund a return of the given pieces would make, for the window of the return in the panel: the API counts it,
 * the panel shows it. The checks run like those of a return: the token (401), seeing orders (403, before the body),
 * the body (400, 415, 422), registering returns (403), the order (404), its status (409). A POST, since the body
 * holds the pieces; nothing is changed. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class ReturnQuoteController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly AuthorizationCheckerInterface $authorization,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/orders/{orderId}/return-quote', name: 'ordering_backoffice_return_quote', requirements: ['orderId' => BackofficeOrderController::UUID], methods: ['POST'])]
    #[IsGranted(PermissionCatalog::ORDERS_VIEW)]
    public function __invoke(
        string $orderId,
        #[RequiredKeysBody]
        ReturnQuoteRequest $quote,
    ): JsonResponse {
        if (!$this->authorization->isGranted(BackofficeOrderAttributes::CHANGE_ORDER_STATUS, StaffTransition::Return)) {
            throw new AccessDeniedException();
        }

        try {
            $refund = $this->handle(new QuoteReturn($orderId, $quote->lines()));
        } catch (InvalidReturnQuantities $refused) {
            throw ReturnLinesInput::unprocessable($quote, $refused);
        }
        \assert($refund instanceof ReturnQuote);

        return new JsonResponse([
            'amount' => $refund->amount,
            'currency' => $refund->currency,
            'dueAt' => $refund->dueAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            'customerNotified' => $refund->customerNotified,
        ]);
    }
}
