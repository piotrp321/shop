<?php

declare(strict_types=1);

namespace App\DemoData\Console;

use App\DemoData\Orders\AddressesLoader;
use App\DemoData\Orders\WishlistLoader;
use App\DemoData\Profile\RunContextFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The step of the generator after the orders: the saved addresses of every customer with orders, the last one the default
 * (AddressesLoader) and the favourite products of a part of them (WishlistLoader, docs/features/wishlist/spec.md). Takes the options of every step; the profile is only checked. Exit codes: 0 done, 1 refused.
 */
#[AsCommand(name: 'demo-data:addresses', description: 'Saves the addresses of the generated orders of each customer in the address book (the last one the default) and the favourites of a part of them.')]
final readonly class AddressesCommand
{
    public function __construct(
        private RunContextFactory $contexts,
        private AddressesLoader $loader,
        private WishlistLoader $wishlist,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Profile of profiles.yaml (not --profile, which the console itself reserves)')]
        string $demoProfile = 'small',
        #[Option(description: 'Reference moment (default: the start of the current UTC day)')]
        ?string $anchor = null,
        #[Option(description: 'Namespace of the seed (a UUID) instead of the one of profiles.yaml')]
        ?string $seed = null,
        #[Option(description: 'Number of products instead of the one of the profile')]
        ?int $products = null,
    ): int {
        try {
            $this->contexts->create($demoProfile, $seed, $products, $anchor);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('addresses: %d, favourites: %d', $this->loader->load(), $this->wishlist->load()));

        return Command::SUCCESS;
    }
}
