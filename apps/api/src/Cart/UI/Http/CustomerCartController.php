<?php

declare(strict_types=1);

namespace App\Cart\UI\Http;

use App\Cart\Application\CartRef;
use App\Cart\Application\Command\AddCartItem;
use App\Cart\Application\Command\ChangeCartItemQuantity;
use App\Cart\Application\Command\MergeGuestCart;
use App\Cart\Application\Command\RemoveCartItem;
use App\Cart\Application\Query\CartSummary;
use App\Cart\Application\Query\GetCart;
use App\Cart\Application\Query\GetCartSummary;
use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Shared\Infrastructure\Http\RateLimit;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The cart of the customer of the token (`sub` of the `shop` realm); its id is never in the path. The first change
 * or merge creates it; reads never do. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final readonly class CustomerCartController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
    ) {
    }

    #[Route('/api/v1/me/cart', name: 'cart_customer_get', methods: ['GET'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::DISCOUNT_PREVIEW, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_GUEST, RateLimit::QUERY_ROUTE_DEFAULT => 'discountCode'])]
    public function get(
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] CartQuery $query = new CartQuery(),
    ): JsonResponse {
        return new JsonResponse($this->dispatch($this->queryBus, new GetCart(CartRef::customer($customer->id()), $query->code())));
    }

    #[Route('/api/v1/me/cart/summary', name: 'cart_customer_summary', methods: ['GET'])]
    public function summary(#[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        $summary = $this->dispatch($this->queryBus, new GetCartSummary(CartRef::customer($customer->id())));
        \assert($summary instanceof CartSummary);

        return new JsonResponse($summary);
    }

    #[Route('/api/v1/me/cart/items', name: 'cart_customer_add_item', methods: ['POST'])]
    public function addItem(
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        AddCartItemRequest $item,
    ): JsonResponse {
        // Validated by the payload mapping: a UUID string and an integer.
        \assert(\is_string($item->variantId) && \is_int($item->quantity));

        return new JsonResponse($this->dispatch($this->commandBus, new AddCartItem(CartRef::customer($customer->id()), $item->variantId, $item->quantity)));
    }

    #[Route('/api/v1/me/cart/items/{variantId}', name: 'cart_customer_change_item', requirements: ['variantId' => GuestCartController::UUID], methods: ['PUT'])]
    public function changeItem(
        #[CurrentUser] AuthenticatedCustomer $customer,
        string $variantId,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        ChangeCartItemQuantityRequest $change,
    ): JsonResponse {
        \assert(\is_int($change->quantity));

        return new JsonResponse($this->dispatch($this->commandBus, new ChangeCartItemQuantity(CartRef::customer($customer->id()), $variantId, $change->quantity)));
    }

    #[Route('/api/v1/me/cart/items/{variantId}', name: 'cart_customer_remove_item', requirements: ['variantId' => GuestCartController::UUID], methods: ['DELETE'])]
    public function removeItem(#[CurrentUser] AuthenticatedCustomer $customer, string $variantId): JsonResponse
    {
        return new JsonResponse($this->dispatch($this->commandBus, new RemoveCartItem(CartRef::customer($customer->id()), $variantId)));
    }

    #[Route('/api/v1/me/cart/merge', name: 'cart_customer_merge', methods: ['POST'])]
    public function merge(
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        MergeGuestCartRequest $merge,
    ): JsonResponse {
        // Validated by the payload mapping: a UUID string.
        \assert(\is_string($merge->guestCartId));

        return new JsonResponse($this->dispatch($this->commandBus, new MergeGuestCart($customer->id(), $merge->guestCartId)));
    }

    /**
     * What the handler returned; a failure of the handler passes on wrapped (ProblemDetailsSubscriber unwraps it).
     */
    private function dispatch(MessageBusInterface $bus, object $message): mixed
    {
        return $bus->dispatch($message)->last(HandledStamp::class)?->getResult();
    }
}
