<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Console;

use App\Backoffice\Application\Access\DemoStaffAccessSeeder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Removes every role and the access of every staff member, then creates the default roles and gives the accounts of the
 * realm file theirs (docs/features/staff-rbac/spec.md, "Dane demo"). Exit codes: 0 done, 1 the guard refused (nothing
 * was changed); a failure of the database or of Keycloak ends the command with the exception.
 */
#[AsCommand(name: 'backoffice:seed-demo', description: 'Removes all staff roles and access and creates the demo ones.')]
final readonly class SeedDemoStaffAccessCommand
{
    public function __construct(
        private DemoStaffAccessSeeder $seeder,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Allow the reset in prod, where it deletes all staff roles and access')]
        bool $forceReset = false,
    ): int {
        if (\in_array($this->environment, ['prod', 'profiler'], true) && !$forceReset) {
            $io->error('The seed deletes all staff roles and access. In prod it needs --force-reset; nothing was changed.');

            return Command::FAILURE;
        }

        $result = $this->seeder->seed();
        $io->success(\sprintf('staff roles: %d, accounts with roles: %d', $result['roles'], $result['assigned']));

        return Command::SUCCESS;
    }
}
