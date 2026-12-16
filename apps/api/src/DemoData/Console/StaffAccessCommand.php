<?php

declare(strict_types=1);

namespace App\DemoData\Console;

use App\DemoData\Accounts\StaffAccessLoader;
use App\DemoData\Profile\RunContextFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Step of the generator: the roles and direct permissions of the generated staff in the shop database (the accounts
 * themselves are reconciled in Keycloak by demo-data:accounts). Exit codes: 0 done, 1 refused (bad option, a default
 * role missing; nothing written).
 */
#[AsCommand(name: 'demo-data:staff-access', description: 'Writes the roles and direct permissions of the generated staff.')]
final readonly class StaffAccessCommand
{
    public function __construct(
        private RunContextFactory $contexts,
        private StaffAccessLoader $loader,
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
    ): int {
        try {
            $total = $this->loader->load($this->contexts->create($demoProfile, $seed, null, $anchor));
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->success(\sprintf('staff access: %d role assignments, %d staff members with direct permissions, %d audit entries', $total['roles'], $total['access'], $total['audit']));

        return Command::SUCCESS;
    }
}
