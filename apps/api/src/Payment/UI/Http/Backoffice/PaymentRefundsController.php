<?php

declare(strict_types=1);

namespace App\Payment\UI\Http\Backoffice;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Payment\Application\Command\CompletePaymentRefund;
use App\Payment\Application\Query\InvalidPaymentRefundCursor;
use App\Payment\Application\Query\ListPaymentRefunds;
use App\Payment\Application\Query\PaymentRefundPage;
use App\Payment\Application\Query\PaymentRefundState;
use App\Payment\Application\Query\RefundCompletionView;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The refunds of payments in the panel (docs/features/payment/spec.md, „Zwroty płatności w panelu”): the list and the
 * completion, both under `finance.refunds.manage`. Every response is `private, no-store`
 * (PrivateResponseCacheSubscriber).
 */
final readonly class PaymentRefundsController
{
    /** A UUID in any letter case; anything else matches no route (404), like an unknown payment. */
    public const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
    ) {
    }

    #[Route('/api/v1/admin/payment-refunds', name: 'payment_backoffice_refunds', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::FINANCE_REFUNDS_MANAGE)]
    public function list(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] PaymentRefundListQuery $query = new PaymentRefundListQuery()): JsonResponse
    {
        // The validation has accepted only one of the states.
        \assert(\is_string($query->state));
        try {
            $page = $this->queryBus->dispatch(new ListPaymentRefunds(PaymentRefundState::from($query->state), $query->after, $query->perPage))->last(HandledStamp::class)?->getResult();
        } catch (InvalidPaymentRefundCursor) {
            // A cursor nobody issued (for this state) is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(PaymentRefundListQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }
        \assert($page instanceof PaymentRefundPage);

        return new JsonResponse(PaymentJson::refunds($page));
    }

    #[Route('/api/v1/admin/payment-refunds/{paymentId}/completion', name: 'payment_backoffice_refund_completion', requirements: ['paymentId' => self::UUID], methods: ['POST'])]
    #[IsGranted(PermissionCatalog::FINANCE_REFUNDS_MANAGE)]
    public function complete(
        string $paymentId,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        CompletePaymentRefundRequest $body,
    ): JsonResponse {
        // Validated by the body: a string or null.
        \assert(null === $body->note || \is_string($body->note));
        $completion = $this->commandBus->dispatch(new CompletePaymentRefund($paymentId, $body->note, $staffMember->id(), $staffMember->username()))->last(HandledStamp::class)?->getResult();
        \assert($completion instanceof RefundCompletionView);

        return new JsonResponse(PaymentJson::completion(strtolower($paymentId), $completion));
    }
}
