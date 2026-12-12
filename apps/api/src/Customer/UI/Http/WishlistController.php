<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Application\Command\AddToWishlist;
use App\Customer\Application\Command\MergeWishlist;
use App\Customer\Application\Command\RemoveFromWishlist;
use App\Customer\Application\Query\ListWishlist;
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
 * The favourite products of the customer of the token (docs/features/wishlist/spec.md). The owner is the `sub` of the
 * token, never a parameter. Every answer is the whole list of product ids, `private, no-store`
 * (PrivateResponseCacheSubscriber).
 */
#[Security(name: 'shop')]
final readonly class WishlistController
{
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-8][0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}';

    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
    ) {
    }

    #[Route('/api/v1/me/wishlist', name: 'customer_wishlist_list', methods: ['GET'])]
    #[OA\Get(operationId: 'getWishlist', summary: 'Favourite products of the customer', tags: ['Customer'], responses: [
        new OA\Response(response: 200, description: 'The list.', content: new OA\JsonContent(ref: new Model(type: WishlistResponse::class))),
        new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
        new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
    ])]
    public function list(#[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        return $this->answer($this->queryBus->dispatch(new ListWishlist($customer->id())));
    }

    #[Route('/api/v1/me/wishlist/merge', name: 'customer_wishlist_merge', methods: ['POST'])]
    #[OA\Post(operationId: 'mergeWishlist', summary: 'Join the list of a guest to the favourites of the customer', description: 'Without repeats, behind the products of the account; what does not fit under the limit of 500 is left out.', tags: ['Customer'], responses: [
        new OA\Response(response: 200, description: 'The list after the merge.', content: new OA\JsonContent(ref: new Model(type: WishlistResponse::class))),
        new ProblemResponse(400, ProblemResponse::INVALID_JSON),
        new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
        new ProblemResponse(415, ProblemResponse::NOT_JSON),
        new ProblemResponse(422, 'More than 500 ids or an id that is not a UUID (problem details with `violations`).'),
        new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
    ])]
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
    #[OA\Put(operationId: 'addToWishlist', summary: 'Add a product to the favourites', description: 'A product already on the list stays where it is.', tags: ['Customer'], responses: [
        new OA\Response(response: 200, description: 'The list.', content: new OA\JsonContent(ref: new Model(type: WishlistResponse::class))),
        new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
        new ProblemResponse(409, 'The customer already has 500 favourite products (`type` wishlist-limit-reached, Polish `detail`).'),
        new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
    ])]
    public function add(#[CurrentUser] AuthenticatedCustomer $customer, string $productId): JsonResponse
    {
        return $this->answer($this->commandBus->dispatch(new AddToWishlist($customer->id(), $productId)));
    }

    #[Route('/api/v1/me/wishlist/{productId}', name: 'customer_wishlist_remove', requirements: ['productId' => self::UUID], methods: ['DELETE'])]
    #[OA\Delete(operationId: 'removeFromWishlist', summary: 'Remove a product from the favourites', description: 'A product that is not on the list is the same answer.', tags: ['Customer'], responses: [
        new OA\Response(response: 200, description: 'The list.', content: new OA\JsonContent(ref: new Model(type: WishlistResponse::class))),
        new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
        new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
    ])]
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
