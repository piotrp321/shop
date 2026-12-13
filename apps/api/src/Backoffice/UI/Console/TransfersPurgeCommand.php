<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Console;

use App\Backoffice\Application\Export\PurgeTransfers;
use App\Backoffice\Application\Notification\NotificationInbox;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The daily purge of the CSV transfers (docs/features/csv-transfer/spec.md, R2) and of the expired panel notifications
 * (docs/features/staff-profile/spec.md), run by a CronJob of the chart.
 */
#[AsCommand(name: 'backoffice:transfers:purge', description: 'Removes the CSV transfers a year after their creation, the uploads and files no job holds, and the panel notifications after 30 days.')]
final readonly class TransfersPurgeCommand
{
    public function __construct(private PurgeTransfers $purge, private NotificationInbox $notifications, private ClockInterface $clock)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $result = ($this->purge)();
        $io->writeln(\sprintf('Expired jobs removed: %d, leftover uploads and files removed: %d.', $result['jobs'], $result['leftovers']));
        $io->writeln(\sprintf('Expired notifications removed: %d.', $this->notifications->purgeExpired($this->clock->now())));

        return Command::SUCCESS;
    }
}
