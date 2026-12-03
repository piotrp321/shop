<?php

declare(strict_types=1);

namespace App\DemoData\Console;

use App\DemoData\Accounts\AccountReconciler;
use App\DemoData\Accounts\KeycloakAdminFactory;
use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Profile\RunContextFactory;
use App\DemoData\Verify\CatalogVerifier;
use App\DemoData\Verify\OrdersVerifier;
use App\DemoData\Verify\PricingVerifier;
use App\DemoData\Verify\VerifiedState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The consistency check after the load (the last step of bin/generate-demo, also on its own). The catalog checks: a
 * published product without a variant, the counts of the tables against the profile, the slugs of the tail (unique,
 * different from the slugs of fixtures/catalog.yaml), a generated product without a brand, a description or parameters
 * and a generated variant without a SKU or an EAN (the seed's own products and variants are left out). The price checks: a variant without a price or history, a price
 * that is not the rule of Pricing, the promotions (ended, at most 1000 variants, no overlap) and the discount codes.
 * The order and stock checks: the number of orders, a variant without a stock record, reserved stock that is not the
 * sum of the active reservations, a last movement that is not the stock, a paid order without an active reservation or
 * a payment of its total, lines less the discount that are not the total, an order with a code without its usage, a
 * customer outside the generated accounts, a history that does not end with the status, a line price that is not the
 * effective price at the placement (a sample of the orders in the large profiles; `--orders` overrides the count).
 * The account checks (Keycloak, the options of demo-data:accounts; `--no-accounts` skips them): in each realm the group
 * demo-data-generated exists and its members are exactly the target set with current data.
 * After a run of the load scenario (W13 of docs/features/performance-program/plan.md): `--load-orders` leaves the orders of the load
 * scenario out of the count of the profile and checks the line prices of every one of them, `--wait-load-orders=<s>`
 * waits first until none of them is new (paid or expired; one still new after the wait is a violation) and
 * `--only-orders` runs only the order and stock checks (the catalog and the prices change under the writes of the scenario).
 * A verification that finds no violation of the orders and the stock is recorded (VerifiedState: the moment it started);
 * one that finds a violation forgets the record. `--scoped` is the check after a measurement of the load scenario that
 * does not repeat the full one: it needs that record (without it nothing is checked, exit 1), checks only the order and
 * stock checks (never the accounts) of the orders and variants that changed since the moment up to which the data is verified (less a margin
 * for the clocks), every line price of them, and on a pass moves the record to the start of its own check. The full
 * verification stays the check of the data as a whole (run it at the end of a window of measurements).
 * Exit codes: 0 no violation, 1 violations (listed), a bad option, no record for `--scoped` or Keycloak not answering.
 */
#[AsCommand(name: 'demo-data:verify', description: 'Checks that the generated data is consistent; lists the violations.')]
final readonly class VerifyCommand
{
    private const int LOAD_ORDERS_POLL_SECONDS = 5;

    public function __construct(
        private RunContextFactory $contexts,
        private CatalogVerifier $catalog,
        private PricingVerifier $pricing,
        private OrdersVerifier $orders,
        private VerifiedState $verified,
        private PersonDictionaries $people,
        private KeycloakAdminFactory $keycloak,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[MapInput]
        AccountsInput $keycloak,
        #[Option(description: 'Profile of profiles.yaml (not --profile, which the console itself reserves)')]
        string $demoProfile = 'small',
        #[Option(description: 'Reference moment (default: the start of the current UTC day)')]
        ?string $anchor = null,
        #[Option(description: 'Namespace of the seed (a UUID) instead of the one of profiles.yaml')]
        ?string $seed = null,
        #[Option(description: 'Number of products instead of the one of the profile')]
        ?int $products = null,
        #[Option(description: 'Check the accounts in Keycloak (--no-accounts: only the database)')]
        bool $accounts = true,
        #[Option(description: 'Number of orders instead of the one of the profile')]
        ?int $orders = null,
        #[Option(description: 'Leave the orders of the load scenario out of the count and check the line prices of each')]
        bool $loadOrders = false,
        #[Option(description: 'Seconds to wait first until no order of the load scenario is new (needs --load-orders)')]
        ?int $waitLoadOrders = null,
        #[Option(description: 'Only the order and stock checks (and the accounts unless --no-accounts)')]
        bool $onlyOrders = false,
        #[Option(description: 'Only the order and stock checks of what changed since the last verification (needs the record of a full one; never the accounts)')]
        bool $scoped = false,
    ): int {
        if (null !== $waitLoadOrders && !$loadOrders) {
            $io->error('--wait-load-orders needs --load-orders');

            return Command::FAILURE;
        }
        if (null !== $waitLoadOrders && $waitLoadOrders < 0) {
            $io->error('--wait-load-orders must be 0 or more seconds');

            return Command::FAILURE;
        }
        try {
            $context = $this->contexts->create($demoProfile, $seed, $products, $anchor, $orders);
            $realms = $accounts && !$scoped ? $keycloak->realms($context, $this->people, $this->keycloak) : [];
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $recorded = $this->verified->current();
        if ($scoped && null === $recorded) {
            $io->error('no full verification is recorded: run demo-data:verify (a full one, e.g. with --only-orders) first; nothing was checked');

            return Command::FAILURE;
        }
        $violations = null === $waitLoadOrders ? [] : $this->waitForLoadOrders($waitLoadOrders);
        if ($loadOrders) {
            $statuses = $this->orders->loadOrderStatuses();
            $io->note(\sprintf('orders of the load scenario: %d (%s)', array_sum($statuses), [] === $statuses ? 'none' : implode(', ', array_map(static fn (string $status, int $count): string => $status.' '.$count, array_keys($statuses), $statuses))));
        }
        $startedAt = $this->verified->now();
        $since = null;
        if ($scoped) {
            $since = $recorded['through'];
            $io->note(\sprintf('scoped to the changes since %s (less %s), relying on the full verification of %s', $since, VerifiedState::MARGIN, $recorded['full']));
        }
        if (!$onlyOrders && !$scoped) {
            $violations = [...$violations, ...$this->catalog->violations($context), ...$this->pricing->violations($context)];
        }
        $violations = [...$violations, ...$this->orders->violations($context, $loadOrders, $since)];
        $reconciler = new AccountReconciler(max(1, $keycloak->pageSize));
        foreach ($realms as [$realm, $directory, $target]) {
            try {
                foreach ($reconciler->differences($directory, $target) as $difference) {
                    $violations[] = $realm.': '.$difference;
                }
            } catch (\RuntimeException|\InvalidArgumentException $e) {
                $io->error(\sprintf('%s: %s', $realm, $e->getMessage()));

                return Command::FAILURE;
            }
        }
        if ([] !== $violations) {
            if (!$scoped) {
                $this->verified->forget();
            }
            $io->error(\sprintf('%d violation(s):', \count($violations)));
            $io->listing($violations);

            return Command::FAILURE;
        }
        if ($scoped) {
            $this->verified->scoped($startedAt);
            $io->success('the data that changed is consistent');

            return Command::SUCCESS;
        }
        $this->verified->full($startedAt);
        $io->success('the generated data is consistent');

        return Command::SUCCESS;
    }

    /**
     * Waits until no order of the load scenario is new (the payments in flight and the expiry of the unpaid ones), at most
     * the given seconds; the orders still new then are a violation.
     *
     * @return list<string>
     */
    private function waitForLoadOrders(int $seconds): array
    {
        $deadline = microtime(true) + $seconds;
        while (($new = $this->orders->newLoadOrders()) > 0 && microtime(true) < $deadline) {
            usleep((int) (1_000_000 * min(self::LOAD_ORDERS_POLL_SECONDS, max(0.1, $deadline - microtime(true)))));
        }

        return 0 === $new ? [] : [\sprintf('%d orders of the load scenario are still new after %d s', $new, $seconds)];
    }
}
