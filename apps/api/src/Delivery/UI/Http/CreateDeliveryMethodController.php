<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Delivery\Application\Command\CreateDeliveryMethod;
use App\Shared\Infrastructure\Http\Idempotency\AdminCreations;
use App\Shared\UI\Http\IdempotencyKeyHeader;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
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

final readonly class CreateDeliveryMethodController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private DeliveryMethodResponder $responder,
        private AdminCreations $creations,
    ) {
    }

    #[Route('/api/v1/admin/delivery-methods', name: 'delivery_create_method', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'createDeliveryMethod',
        summary: 'Create a delivery method',
        description: 'Requires the `system.delivery_methods.manage` permission. The name is unique among all methods (also the inactive ones) without regard to case; '
            .'at most 20 methods are active. A method is never deleted; it is disabled with `active` false.'.IdempotencyKeyHeader::REPLAY,
        tags: ['Delivery'],
        parameters: [
            new OA\Parameter(name: IdempotencyKeyHeader::NAME, in: 'header', required: true, description: IdempotencyKeyHeader::DESCRIPTION, schema: new OA\Schema(type: 'string', maxLength: 100, minLength: 1, pattern: IdempotencyKeyHeader::PATTERN)),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CreateDeliveryMethodRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The created method (`Location` names it).', content: new OA\JsonContent(ref: new Model(type: DeliveryMethodResponse::class))),
            new OA\Response(response: 200, description: 'The method created earlier by a request with the same key and body.', content: new OA\JsonContent(ref: new Model(type: DeliveryMethodResponse::class))),
            new ProblemResponse(400, 'The body is not valid JSON, also a text that is not valid UTF-8, or the `Idempotency-Key` header is missing or malformed (problem details, the header with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `system.delivery_methods.manage` permission (problem details).'),
            new ProblemResponse(409, 'Another method has the name (`delivery-method-name-taken`) or an active method would be the 21st (`delivery-method-limit-reached`), or the key was used for another body (`creation-key-reused`); see `DeliveryConflictProblem`. Nothing is changed.', 'DeliveryConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type (problem details with `violations`, each at its field, with a Polish `title`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::SYSTEM_DELIVERY_METHODS_MANAGE)]
    public function __invoke(#[CurrentUser] AuthenticatedStaffMember $staffMember, Request $request, #[RequiredKeysBody] CreateDeliveryMethodRequest $method): JsonResponse
    {
        // Validated by the payload mapping.
        \assert(\is_string($method->name) && \is_int($method->priceGross) && \is_bool($method->active) && \is_int($method->position));
        \assert((null === $method->description || \is_string($method->description)) && (null === $method->freeFromGross || \is_int($method->freeFromGross)));
        \assert((null === $method->trackingUrlTemplate || \is_string($method->trackingUrlTemplate)) && \is_string($method->kind));

        $key = IdempotencyKeyHeader::of($request);
        $creation = $this->creations->create($staffMember->id(), $key, 'createDeliveryMethod', $method, fn (string $id) => $this->commandBus->dispatch(new CreateDeliveryMethod(
            $id,
            $method->name,
            $method->description,
            $method->priceGross,
            $method->freeFromGross,
            $method->active,
            $method->position,
            $method->trackingUrlTemplate,
            $method->kind,
        )));

        if (!$creation->created) {
            return $this->responder->respond($creation->id, Response::HTTP_OK);
        }
        $response = $this->responder->respond($creation->id, Response::HTTP_CREATED);
        $response->headers->set('Location', '/api/v1/admin/delivery-methods/'.$creation->id);

        return $response;
    }
}
