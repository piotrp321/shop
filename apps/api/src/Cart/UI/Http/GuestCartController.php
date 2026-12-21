<?php

declare(strict_types=1);

namespace App\Cart\UI\Http;

use App\Cart\Application\CartRef;
use App\Cart\Application\Command\AddCartItem;
use App\Cart\Application\Command\ChangeCartItemQuantity;
use App\Cart\Application\Command\CreateGuestCart;
use App\Cart\Application\Command\RemoveCartItem;
use App\Cart\Application\Query\CartSummary;
use App\Cart\Application\Query\GetCart;
use App\Cart\Application\Query\GetCartSummary;
use App\Cart\Application\View\CartView;
use App\Shared\Infrastructure\Http\RateLimit;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The cart of a guest, without a token: the cart id is the key to it. An unknown, expired or merged cart is a 404
 * like an id that is not a UUID. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final readonly class GuestCartController
{
    /** A UUID in any letter case; anything else matches no route (404), like an unknown cart. */
    public const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * Without a body an empty cart; with the body of POST …/items a cart that holds that line, made in one step. The
     * line is judged like an addition (a refusal makes no cart), and the rate limit of the creation is the only one
     * that counts: the first line is not a second change.
     */
    #[Route('/api/v1/guest-carts', name: 'cart_guest_create', methods: ['POST'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::GUEST_CART_CREATE])]
    public function create(
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        ?AddCartItemRequest $item = null,
    ): JsonResponse {
        $variantId = null;
        $quantity = null;
        if (null !== $item) {
            // Validated by the payload mapping: a UUID string and an integer.
            \assert(\is_string($item->variantId) && \is_int($item->quantity));
            $variantId = $item->variantId;
            $quantity = $item->quantity;
        }
        $view = $this->dispatch($this->commandBus, new CreateGuestCart($variantId, $quantity));
        \assert($view instanceof CartView && null !== $view->id);

        return new JsonResponse($view, Response::HTTP_CREATED, [
            'Location' => $this->urls->generate('cart_guest_get', ['cartId' => $view->id]),
        ]);
    }

    #[Route('/api/v1/guest-carts/{cartId}', name: 'cart_guest_get', requirements: ['cartId' => self::UUID], methods: ['GET'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::DISCOUNT_PREVIEW, RateLimit::QUERY_ROUTE_DEFAULT => 'discountCode'])]
    public function get(
        string $cartId,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] CartQuery $query = new CartQuery(),
    ): JsonResponse {
        return new JsonResponse($this->dispatch($this->queryBus, new GetCart(CartRef::guest($cartId), $query->code())));
    }

    #[Route('/api/v1/guest-carts/{cartId}/summary', name: 'cart_guest_summary', requirements: ['cartId' => self::UUID], methods: ['GET'])]
    public function summary(string $cartId): JsonResponse
    {
        $summary = $this->dispatch($this->queryBus, new GetCartSummary(CartRef::guest($cartId)));
        \assert($summary instanceof CartSummary);

        return new JsonResponse($summary);
    }

    #[Route('/api/v1/guest-carts/{cartId}/items', name: 'cart_guest_add_item', requirements: ['cartId' => self::UUID], methods: ['POST'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::GUEST_CART_WRITE])]
    public function addItem(
        string $cartId,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        AddCartItemRequest $item,
    ): JsonResponse {
        // Validated by the payload mapping: a UUID string and an integer.
        \assert(\is_string($item->variantId) && \is_int($item->quantity));

        return new JsonResponse($this->dispatch($this->commandBus, new AddCartItem(CartRef::guest($cartId), $item->variantId, $item->quantity)));
    }

    #[Route('/api/v1/guest-carts/{cartId}/items/{variantId}', name: 'cart_guest_change_item', requirements: ['cartId' => self::UUID, 'variantId' => self::UUID], methods: ['PUT'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::GUEST_CART_WRITE])]
    public function changeItem(
        string $cartId,
        string $variantId,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        ChangeCartItemQuantityRequest $change,
    ): JsonResponse {
        \assert(\is_int($change->quantity));

        return new JsonResponse($this->dispatch($this->commandBus, new ChangeCartItemQuantity(CartRef::guest($cartId), $variantId, $change->quantity)));
    }

    #[Route('/api/v1/guest-carts/{cartId}/items/{variantId}', name: 'cart_guest_remove_item', requirements: ['cartId' => self::UUID, 'variantId' => self::UUID], methods: ['DELETE'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::GUEST_CART_WRITE])]
    public function removeItem(string $cartId, string $variantId): JsonResponse
    {
        return new JsonResponse($this->dispatch($this->commandBus, new RemoveCartItem(CartRef::guest($cartId), $variantId)));
    }

    /**
     * What the handler returned; a failure of the handler passes on wrapped (ProblemDetailsSubscriber unwraps it).
     */
    private function dispatch(MessageBusInterface $bus, object $message): mixed
    {
        return $bus->dispatch($message)->last(HandledStamp::class)?->getResult();
    }
}
