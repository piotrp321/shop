<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\DiscountCode;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Command\CreateDiscountCode;
use App\Pricing\Domain\DiscountCode\DiscountKind;
use App\Pricing\UI\Http\Promotion\Rfc3339;
use App\Shared\Infrastructure\Http\Idempotency\AdminCreations;
use App\Shared\UI\Http\IdempotencyKeyHeader;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class CreateDiscountCodeController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private DiscountCodeResponder $responder,
        private DiscountCodeBodyReader $reader,
        private AdminCreations $creations,
    ) {
    }

    #[Route('/api/v1/admin/discount-codes', name: 'pricing_create_discount_code', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'createDiscountCode',
        summary: 'Create a discount code',
        description: 'Creates a percent or an amount code with its period, minimum order and usage limit. Requires the '
            .'`marketing.discount_codes.manage` permission. The text is unique among all codes for ever, without regard to case. The code names the staff '
            .'member of the token.'.IdempotencyKeyHeader::REPLAY,
        tags: ['Pricing'],
        parameters: [
            new OA\Parameter(name: IdempotencyKeyHeader::NAME, in: 'header', required: true, description: IdempotencyKeyHeader::DESCRIPTION, schema: new OA\Schema(type: 'string', maxLength: 100, minLength: 1, pattern: IdempotencyKeyHeader::PATTERN)),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CreateDiscountCodeRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The created code (`Location` names it).', content: new OA\JsonContent(ref: new Model(type: DiscountCodeResponse::class))),
            new OA\Response(response: 200, description: 'The code created earlier by a request with the same key and body.', content: new OA\JsonContent(ref: new Model(type: DiscountCodeResponse::class))),
            new ProblemResponse(400, 'The body is not valid JSON, or the `Idempotency-Key` header is missing or malformed (problem details, the header with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `marketing.discount_codes.manage` permission (problem details).'),
            new ProblemResponse(409, 'Another code has the same text (`discount-code-taken`), or the key was used for another body (`creation-key-reused`); see `PricingConflictProblem`. Nothing is changed.', 'PricingConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type (problem details with `violations`, each at its field, with a Polish `title`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::MARKETING_DISCOUNT_CODES_MANAGE)]
    public function __invoke(
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        Request $request,
    ): JsonResponse {
        $body = $this->reader->read($request, CreateDiscountCodeRequest::class);
        // Validated by the reader.
        \assert(\is_string($body->code) && \is_string($body->kind) && \is_int($body->value) && \is_bool($body->enabled) && \is_bool($body->combinesWithCatalog) && \is_bool($body->combinesWithCart) && \is_bool($body->combinesWithFreeDelivery));
        \assert((null === $body->minimumOrderGross || \is_int($body->minimumOrderGross)) && (null === $body->usageLimit || \is_int($body->usageLimit)));
        $key = IdempotencyKeyHeader::of($request);

        try {
            $creation = $this->creations->create($staffMember->id(), $key, 'createDiscountCode', $body, fn (string $id) => $this->commandBus->dispatch(new CreateDiscountCode(
                $id,
                $body->code,
                DiscountKind::from($body->kind),
                $body->value,
                $body->minimumOrderGross,
                Rfc3339::parse($body->startsAt) ?? throw new \LogicException('Validated by the reader.'),
                Rfc3339::parse($body->endsAt),
                $body->usageLimit,
                $body->enabled,
                $body->combinesWithCatalog,
                $body->combinesWithCart,
                $body->combinesWithFreeDelivery,
                $staffMember->id(),
                $staffMember->username(),
            )));
        } catch (\Throwable $cause) {
            throw DiscountCodeWriteFailures::translate($cause, $body);
        }

        if (!$creation->created) {
            return $this->responder->respond($creation->id, Response::HTTP_OK);
        }
        $response = $this->responder->respond($creation->id, Response::HTTP_CREATED);
        $response->headers->set('Location', '/api/v1/admin/discount-codes/'.$creation->id);

        return $response;
    }
}
