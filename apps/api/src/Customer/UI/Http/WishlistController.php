<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Application\Command\AddToWishlist;
use App\Customer\Application\Command\MergeWishlist;
use App\Customer\Application\Command\RemoveFromWishlist;
use App\Customer\Application\Query\ListWishlist;
use App\Customer\Application\Security\AuthenticatedCustomer;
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
 * The favourite products of the customer of the token (docs/features/wishlist/spec.md). The owner is the `sub` of the
 * token, never a parameter. Every answer is the whole list of product ids, `private, no-store`
 * (PrivateResponseCacheSubscriber).
 */
final readonly class WishlistController
{
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-8][0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}';

    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
    ) {
    }

    #[Route('/api/v1/me/wishlist', name: 'customer_wishlist_list', methods: ['GET'])]
    public function list(#[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        return $this->answer($this->queryBus->dispatch(new ListWishlist($customer->id())));
    }

    #[Route('/api/v1/me/wishlist/merge', name: 'customer_wishlist_merge', methods: ['POST'])]
    public function merge(
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        MergeWishlistRequest $body,
    ): JsonResponse {
        // Validated by the payload mapping: a list of UUID strings.
        \assert(\is_array($body->productIds) && array_is_list($body->productIds));
        /** @var list<string> $ids */
        $ids = $body->productIds;

        return $this->answer($this->commandBus->dispatch(new MergeWishlist($customer->id(), $ids)));
    }

    #[Route('/api/v1/me/wishlist/{productId}', name: 'customer_wishlist_add', requirements: ['productId' => self::UUID], methods: ['PUT'])]
    public function add(#[CurrentUser] AuthenticatedCustomer $customer, string $productId): JsonResponse
    {
        return $this->answer($this->commandBus->dispatch(new AddToWishlist($customer->id(), $productId)));
    }

    #[Route('/api/v1/me/wishlist/{productId}', name: 'customer_wishlist_remove', requirements: ['productId' => self::UUID], methods: ['DELETE'])]
    public function remove(#[CurrentUser] AuthenticatedCustomer $customer, string $productId): JsonResponse
    {
        return $this->answer($this->commandBus->dispatch(new RemoveFromWishlist($customer->id(), $productId)));
    }

    private function answer(Envelope $envelope): JsonResponse
    {
        $ids = $envelope->last(HandledStamp::class)?->getResult();
        \assert(\is_array($ids));
        /** @var list<string> $ids */

        return new JsonResponse(new WishlistResponse($ids));
    }
}
