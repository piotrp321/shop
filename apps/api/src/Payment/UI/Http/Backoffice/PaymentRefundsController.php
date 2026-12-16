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
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listPaymentRefunds',
        summary: 'Refunds of payments',
        description: 'The payments the shop must refund by hand, outside the shop: paid after the order was cancelled, after its '
            .'payment deadline, or a second time. `pending` (the default) lists the refunds to do, oldest first; `completed` '
            .'the ones done, newest first, with who marked them and the note. Keyset pages: `after` is the `nextCursor` of '
            .'the previous page of the same state. Requires the `finance.refunds.manage` permission.',
        tags: ['Payment'],
        parameters: [
            new OA\Parameter(name: 'state', in: 'query', required: false, description: 'Which refunds: to do or done.', schema: new OA\Schema(type: 'string', enum: PaymentRefundListQuery::STATES, default: 'pending')),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `nextCursor` of the previous page of the same state.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: PaymentRefundListQuery::MAX_CURSOR_LENGTH)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: ListPaymentRefunds::MAX_PER_PAGE, default: ListPaymentRefunds::DEFAULT_PER_PAGE)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the list. Possibly an empty one.', content: new OA\JsonContent(ref: '#/components/schemas/PaymentRefundList')),
            new ProblemResponse(400, 'Invalid query parameters or paging cursor, also a cursor of the other state (problem details with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.refunds.manage` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'completePaymentRefund',
        summary: 'Mark the refund of a payment as done',
        description: 'Records that the money of the payment was returned outside the shop: when, by whom (from the token) and an '
            .'optional note. Once per payment: a payment that needs no refund, or whose refund is done already, is a 409. '
            .'Requires the `finance.refunds.manage` permission.',
        tags: ['Payment'],
        parameters: [
            new OA\Parameter(name: 'paymentId', in: 'path', required: true, description: 'Payment id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CompletePaymentRefundRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The completion as saved.', content: new OA\JsonContent(ref: '#/components/schemas/PaymentRefundCompletion')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.refunds.manage` permission (problem details).'),
            new ProblemResponse(404, 'No such payment, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The payment needs no refund, or its refund is done already (problem details with a stable `type`, see `PaymentRefundConflictProblem`). Nothing is changed.', 'PaymentRefundConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The key is missing or of a wrong type, or the note breaks its rules (problem details with Polish `violations`). Nothing is changed.'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
