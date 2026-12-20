<?php

declare(strict_types=1);

namespace App\DemoData\Console;

use App\DemoData\Profile\RunContextFactory;
use App\DemoData\Verify\CatalogVerifier;
use App\DemoData\Verify\InvoicesVerifier;
use App\DemoData\Verify\OrdersVerifier;
use App\DemoData\Verify\PricingVerifier;
use App\DemoData\Verify\SearchIndexVerifier;
use App\DemoData\Verify\VerifiedState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The consistency check of the generated data: a command of its own, which bin/generate-demo does not run (`make seed-scale`
 * runs it after the generator and reports the result; on a cluster it is W13 of measure.sh). It changes nothing but its own
 * record. It checks completeness and the consistency between tables, over the whole data (no sampling but the line prices
 * of the large profiles); what the generator tests and the constraints of the database prove is not repeated here, and
 * neither are the accounts in Keycloak (demo-data:accounts reconciles them).
 * The catalog checks: a published product without a variant and the number of generated products against the profile.
 * The price checks: a variant without a price or history, a current price that is not the last entry of the history, a
 * price without a variant.
 * The order and stock checks: a missing order of the generator (the numbers of its range; orders past the range are no
 * violation by origin and are not counted), a variant without a stock record, reserved stock that is not the
 * sum of the active reservations, a last movement that is not the stock, a paid order without an active reservation or
 * a payment of its total, lines less the discount that are not the total, an order with a code without its usage, a
 * customer outside the generated accounts, a line price that is not the effective price at the placement (a sample of
 * the orders in the large profiles; `--orders` overrides the count).
 * The document checks (not with `--scoped`): a generated order shipped by the anchor without one invoice of its total, one
 * returned by the anchor without the correction of its return, a series of numbers with a gap or a repeated number.
 * The search index check (every mode, last and only when the database has no violation; `--index-sample=0` leaves it out): the document of each product of a sample
 * (`--index-sample` generated products drawn uniformly by the seed, and with `--scoped` also up to as many of the products whose price or
 * stock changed) against the database: present, its status, product version and variants, the effective price and the
 * purchasability of each variant (SearchIndexVerifier); a difference is read again until it is gone or `--index-wait`
 * seconds pass (the delay of the indexing).
 * After a run of the load scenario (W13 of docs/features/performance-program/spec.md): the line prices of every order past
 * the range of the generator are checked, `--wait-load-orders=<s>` waits first until no order of the scenario is new
 * (paid or expired; one still new after the wait is a violation) and `--only-orders` leaves out the catalog and price checks (the catalog and the prices change under the writes of the scenario).
 * A verification that finds no violation of the orders and the stock is recorded (VerifiedState: the moment it started);
 * one that finds a violation forgets the record. A difference of the search index alone fails the run (exit 1) but keeps
 * and moves the record as a pass would: the record is of the database, the index is a read model. `--scoped` is the check after a measurement of the load scenario that
 * does not repeat the full one: it needs that record (without it nothing is checked, exit 1), checks only the order and
 * stock checks of the orders and variants that changed since the moment up to which the data is verified (less a margin
 * for the clocks), every line price of them, and on a pass moves the record to the start of its own check. The full
 * verification stays the check of the data as a whole (run it at the end of a window of measurements).
 * Exit codes: 0 no violation, 1 violations (listed), a bad option or no record for `--scoped`.
 */
#[AsCommand(name: 'demo-data:verify', description: 'Checks that the generated data is consistent; lists the violations.')]
final readonly class VerifyCommand
{
    private const int LOAD_ORDERS_POLL_SECONDS = 5;
    private const int INDEX_SAMPLE = 1000;
    private const int INDEX_WAIT_SECONDS = 60;

    public function __construct(
        private RunContextFactory $contexts,
        private CatalogVerifier $catalog,
        private PricingVerifier $pricing,
        private OrdersVerifier $orders,
        private InvoicesVerifier $invoices,
        private VerifiedState $verified,
        private SearchIndexVerifier $searchIndex,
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
        #[Option(description: 'Number of orders instead of the one of the profile')]
        ?int $orders = null,
        #[Option(description: 'Seconds to wait first until no order of the load scenario is new')]
        ?int $waitLoadOrders = null,
        #[Option(description: 'Without the catalog and price checks (they change under the writes of the load scenario)')]
        bool $onlyOrders = false,
        #[Option(description: 'Only the order and stock checks of what changed since the last verification (needs the record of a full one)')]
        bool $scoped = false,
        #[Option(description: 'Products whose search index document is compared with the database (0: none)')]
        int $indexSample = self::INDEX_SAMPLE,
        #[Option(description: 'Seconds a difference of the search index may take to disappear (the delay of the indexing)')]
        int $indexWait = self::INDEX_WAIT_SECONDS,
    ): int {
        foreach (['--wait-load-orders must be 0 or more seconds' => $waitLoadOrders ?? 0, '--index-sample must be 0 or more products' => $indexSample, '--index-wait must be 0 or more seconds' => $indexWait] as $error => $value) {
            if ($value < 0) {
                $io->error($error);

                return Command::FAILURE;
            }
        }
        try {
            $context = $this->contexts->create($demoProfile, $seed, $products, $anchor, $orders);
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
        if (null !== $waitLoadOrders) {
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
        $violations = [...$violations, ...$this->orders->violations($context, $since)];
        if (!$scoped) {
            $violations = [...$violations, ...$this->invoices->violations($context)];
        }
        if ([] !== $violations) {
            // Before the index is read: a failure of Elasticsearch must not keep the record this run disproves.
            if (!$scoped) {
                $this->verified->forget();
            }
            $io->error(\sprintf('%d violation(s):', \count($violations)));
            $io->listing($violations);

            return Command::FAILURE;
        }
        // Last: the more time the queues of the indexing have had, the fewer differences have to be read again.
        $indexViolations = $this->searchIndex->violations($context, $indexSample, $since, $indexWait);
        // The record is of the database (the orders and the stock): a difference of the index, a read model, fails the run
        // but keeps it, so the scoped check after a measurement still has the data it relies on.
        if ($scoped) {
            $this->verified->scoped($startedAt);
        } else {
            $this->verified->full($startedAt);
        }
        if ([] !== $indexViolations) {
            $io->error(\sprintf('%d violation(s) of the search index (the database is consistent and recorded as verified):', \count($indexViolations)));
            $io->listing($indexViolations);

            return Command::FAILURE;
        }
        $io->success($scoped ? 'the data that changed is consistent' : 'the generated data is consistent');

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
