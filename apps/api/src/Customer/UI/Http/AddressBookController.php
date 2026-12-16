<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Application\Command\AddAddress;
use App\Customer\Application\Command\AddressFields;
use App\Customer\Application\Command\ChangeAddress;
use App\Customer\Application\Command\MakeAddressDefault;
use App\Customer\Application\Command\RemoveAddress;
use App\Customer\Application\Query\AddressView;
use App\Customer\Application\Query\ListAddresses;
use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The address book of the customer of the token (docs/features/checkout-delivery/spec.md, D1–D2). The owner is the
 * `sub` of the token, never a parameter: an address of another customer is the same 404 as an unknown one. Every
 * answer is the whole book, `private, no-store` (PrivateResponseCacheSubscriber).
 */
#[Security(name: 'shop')]
final readonly class AddressBookController
{
    private const string ID = '[^/]+';

    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
    ) {
    }

    #[Route('/api/v1/me/addresses', name: 'customer_addresses_list', methods: ['GET'])]
    #[OA\Get(operationId: 'listAddresses', summary: 'Saved addresses of the customer', tags: ['Customer'], responses: [
        new OA\Response(response: 200, description: 'The book.', content: new OA\JsonContent(ref: new Model(type: AddressBookResponse::class))),
        new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
        new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
    ])]
    public function list(#[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        return $this->book($this->queryBus->dispatch(new ListAddresses($customer->id())), Response::HTTP_OK);
    }

    #[Route('/api/v1/me/addresses', name: 'customer_addresses_add', methods: ['POST'])]
    #[OA\Post(operationId: 'addAddress', summary: 'Save a new address', description: 'The first address becomes the default.', tags: ['Customer'], responses: [
        new OA\Response(response: 201, description: 'The book with the new address.', content: new OA\JsonContent(ref: new Model(type: AddressBookResponse::class))),
        new ProblemResponse(400, ProblemResponse::INVALID_JSON),
        new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
        new ProblemResponse(409, 'The customer already has 20 addresses (`type` address-limit-reached, Polish `detail`).'),
        new ProblemResponse(415, ProblemResponse::NOT_JSON),
        new ProblemResponse(422, 'A field breaks its rule (problem details with `violations` at the keys).'),
        new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
    ])]
    public function add(
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        AddressRequest $body,
    ): JsonResponse {
        return $this->book($this->commandBus->dispatch(new AddAddress($customer->id(), self::fields($body))), Response::HTTP_CREATED);
    }

    #[Route('/api/v1/me/addresses/{addressId}', name: 'customer_addresses_change', requirements: ['addressId' => self::ID], methods: ['PUT'])]
    #[OA\Put(operationId: 'changeAddress', summary: 'Change a saved address', tags: ['Customer'], responses: [
        new OA\Response(response: 200, description: 'The book.', content: new OA\JsonContent(ref: new Model(type: AddressBookResponse::class))),
        new ProblemResponse(400, ProblemResponse::INVALID_JSON),
        new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
        new ProblemResponse(404, 'No such address of the customer.'),
        new ProblemResponse(415, ProblemResponse::NOT_JSON),
        new ProblemResponse(422, 'A field breaks its rule (problem details with `violations` at the keys).'),
        new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
    ])]
    public function change(
        #[CurrentUser] AuthenticatedCustomer $customer,
        string $addressId,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        AddressRequest $body,
    ): JsonResponse {
        return $this->book($this->commandBus->dispatch(new ChangeAddress($customer->id(), $addressId, self::fields($body))), Response::HTTP_OK);
    }

    #[Route('/api/v1/me/addresses/{addressId}', name: 'customer_addresses_remove', requirements: ['addressId' => self::ID], methods: ['DELETE'])]
    #[OA\Delete(operationId: 'removeAddress', summary: 'Remove a saved address', description: 'Removing the default leaves the book without one.', tags: ['Customer'], responses: [
        new OA\Response(response: 200, description: 'The book.', content: new OA\JsonContent(ref: new Model(type: AddressBookResponse::class))),
        new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
        new ProblemResponse(404, 'No such address of the customer.'),
        new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
    ])]
    public function remove(#[CurrentUser] AuthenticatedCustomer $customer, string $addressId): JsonResponse
    {
        return $this->book($this->commandBus->dispatch(new RemoveAddress($customer->id(), $addressId)), Response::HTTP_OK);
    }

    #[Route('/api/v1/me/addresses/{addressId}/default', name: 'customer_addresses_default', requirements: ['addressId' => self::ID], methods: ['PUT'])]
    #[OA\Put(operationId: 'makeAddressDefault', summary: 'Make a saved address the default', tags: ['Customer'], responses: [
        new OA\Response(response: 200, description: 'The book.', content: new OA\JsonContent(ref: new Model(type: AddressBookResponse::class))),
        new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
        new ProblemResponse(404, 'No such address of the customer.'),
        new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
    ])]
    public function makeDefault(#[CurrentUser] AuthenticatedCustomer $customer, string $addressId): JsonResponse
    {
        return $this->book($this->commandBus->dispatch(new MakeAddressDefault($customer->id(), $addressId)), Response::HTTP_OK);
    }

    private static function fields(AddressRequest $body): AddressFields
    {
        // Validated by the payload mapping: strings.
        \assert(\is_string($body->fullName) && \is_string($body->phone) && \is_string($body->street) && \is_string($body->postalCode) && \is_string($body->city));

        return new AddressFields($body->fullName, $body->phone, $body->street, $body->postalCode, $body->city);
    }

    private function book(Envelope $envelope, int $status): JsonResponse
    {
        $views = $envelope->last(HandledStamp::class)?->getResult();
        \assert(\is_array($views));
        /** @var list<AddressView> $views */

        return new JsonResponse(AddressBookResponse::of($views), $status);
    }
}
