<?php

declare(strict_types=1);

namespace App\DemoTraffic;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One run of the demo traffic (docs/features/demo-traffic/spec.md): the orders of the window, then every step that is
 * due. Started every few minutes by the CronJob of the chart (or the service of compose); one run at a time (an
 * advisory lock, next to `concurrencyPolicy: Forbid`).
 */
#[AsCommand(name: 'demo-traffic:run', description: 'Simulates the customers and the staff of the demo shop for one window (docs/features/demo-traffic/spec.md)')]
final class RunDemoTrafficCommand extends Command
{
    /** The key of the advisory lock of the runs ("demotraf" in ASCII); demo-traffic:hold takes it too. */
    public const int LOCK = 0x64656D6F74726166;

    public function __construct(
        private readonly Connection $connection,
        private readonly Market $market,
        private readonly Shopper $shopper,
        private readonly Desk $desk,
        private readonly Attempts $attempts,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('window', null, InputOption::VALUE_REQUIRED, 'Seconds of traffic of this run: the interval of the schedule', '300')
            ->addOption('anchor', null, InputOption::VALUE_REQUIRED, 'The anchor of the demo data (where the generated history ends): the rate of the orders comes from the weeks before it; without it no order is drawn')
            ->addOption('orders', null, InputOption::VALUE_REQUIRED, 'Places exactly this many orders instead of the draw (a check by hand)')
            ->addOption('max-orders', null, InputOption::VALUE_REQUIRED, 'At most this many orders in the run', '200')
            ->addOption('max-steps', null, InputOption::VALUE_REQUIRED, 'At most this many steps of each kind in the run', '500');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $window = self::positive($input->getOption('window'), 'window', 3600);
        $maxOrders = self::positive($input->getOption('max-orders'), 'max-orders', 10_000);
        $maxSteps = self::positive($input->getOption('max-steps'), 'max-steps', 10_000);
        $forced = null === $input->getOption('orders') ? null : self::positive($input->getOption('orders'), 'orders', 10_000);
        $anchor = self::anchor($input->getOption('anchor'));

        if (true !== $this->connection->fetchOne('SELECT pg_try_advisory_lock(?)', [self::LOCK], [ParameterType::INTEGER])) {
            $output->writeln('Another run of the demo traffic is in progress; this one does nothing.');

            return Command::SUCCESS;
        }
        try {
            $now = \DateTimeImmutable::createFromInterface($this->clock->now());
            $tally = new Tally();
            $expected = null === $anchor ? 0.0 : $this->market->expectedOrders($now, $window, $anchor);
            $orders = null === $forced ? min(self::poisson($expected), $maxOrders) : $forced;
            // The samples come from the generated history: between its end and the first order of the simulator there may be
            // weeks without orders, and every random moment of them would lead to the same order after the gap.
            $history = null === $anchor ? $now : min($anchor, $now);
            $wanted = [];
            for ($i = 0; $i < $orders; ++$i) {
                $this->attempts->run($tally, 'order', function () use ($now, $history, &$wanted): void {
                    $variants = $this->shopper->chooseVariants($history);
                    // Also when the order is refused: a variant sold out would otherwise never get a delivery.
                    array_push($wanted, ...array_keys($variants));
                    $this->shopper->placeOrder($variants, $now, $history);
                });
            }
            $this->desk->restock($wanted, $now, $tally);
            $this->desk->run($now, $history, $maxSteps, $tally);
        } finally {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(?)', [self::LOCK], [ParameterType::INTEGER]);
        }

        $output->writeln(null === $anchor && null === $forced
            ? 'No --anchor: no order drawn, only the due steps.'
            : \sprintf('Expected %.2f orders in %d s, drew %d.', $expected, $window, $orders));
        foreach ($tally->counts() as $kind => $count) {
            $output->writeln(\sprintf('%-15s done %d, refused %d, failed %d', $kind, $count['done'], $count['refused'], $count['failed']));
            foreach ($tally->refusals($kind) as $reason => $times) {
                $output->writeln(\sprintf('  refused %d: %s', $times, $reason));
            }
        }

        // Each failure is in the log already (Attempts); the exit code fails the Job, so the alert CronJobFailed fires.
        return 0 === $tally->failed() ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * A draw of the Poisson distribution with the mean: the number of orders of a window when they come independently.
     */
    private static function poisson(float $mean): int
    {
        if ($mean <= 0.0) {
            return 0;
        }
        if ($mean > 50.0) {
            // The normal approximation: the product of the uniform draws below underflows for large means.
            $normal = sqrt(-2.0 * log(self::uniform())) * cos(2.0 * \M_PI * self::uniform());

            return max(0, (int) round($mean + sqrt($mean) * $normal));
        }
        $limit = exp(-$mean);
        $count = 0;
        for ($product = self::uniform(); $product > $limit; $product *= self::uniform()) {
            ++$count;
        }

        return $count;
    }

    /**
     * A uniform draw in (0, 1].
     */
    private static function uniform(): float
    {
        return random_int(1, \PHP_INT_MAX) / \PHP_INT_MAX;
    }

    private static function anchor(mixed $value): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }
        // The forms of --anchor of the generator: a UTC moment or a date (its midnight UTC).
        $utc = new \DateTimeZone('UTC');
        $anchor = \is_string($value) ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $value, $utc) ?: \DateTimeImmutable::createFromFormat(\DATE_ATOM, str_replace('Z', '+00:00', $value))) : false;
        if (false === $anchor) {
            throw new \InvalidArgumentException('--anchor must be a date or a UTC moment, like 2026-11-19 or 2026-11-19T00:00:00Z.');
        }

        return $anchor;
    }

    private static function positive(mixed $value, string $name, int $max): int
    {
        if (!\is_string($value) || 1 !== preg_match('/^[1-9][0-9]{0,5}$/', $value) || (int) $value > $max) {
            throw new \InvalidArgumentException(\sprintf('--%s must be a whole number from 1 to %d.', $name, $max));
        }

        return (int) $value;
    }
}
