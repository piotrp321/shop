<?php

declare(strict_types=1);

namespace App\Cart\Application\Command;

use App\Cart\Application\Port\Clock;
use App\Cart\Application\ProductDataLoader;
use App\Cart\Application\View\CartView;
use App\Cart\Application\View\CartViewBuilder;
use App\Cart\Domain\Cart;
use App\Cart\Domain\CartId;
use App\Cart\Domain\CartRepository;
use App\Cart\Domain\Quantity;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateGuestCartHandler
{
    public function __construct(
        private CartRepository $carts,
        private CartViewBuilder $views,
        private ProductDataLoader $products,
        private Clock $clock,
    ) {
    }

    /**
     * The first line is judged before anything is stored, by the rules of AddCartItemHandler: a refused line leaves
     * no cart behind, and the cart is written once, with its line.
     */
    public function __invoke(CreateGuestCart $command): CartView
    {
        $now = $this->clock->now();
        $cart = Cart::createForGuest(CartId::generate(), $now);
        if (null === $command->variantId || null === $command->quantity) {
            $this->carts->add($cart);

            return $this->views->empty($cart->id());
        }

        $quantity = Quantity::of($command->quantity);
        [$variantId, $data] = $this->products->loadForAddition($command->variantId, []);
        $cart->add($variantId, $quantity, $data->offerFor($variantId), $now);
        $this->carts->add($cart);

        return $this->views->build($cart->id(), $cart->lines(), $data);
    }
}
