<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Application;

use App\Invoicing\Application\BillingDetailsOfDeletedAccounts;
use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\CustomerAccounts;
use App\Invoicing\Domain\BillingProfile;
use App\Invoicing\Domain\BillingProfileRepository;
use App\Invoicing\UI\Console\ForgetDeletedAccountsCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The details of the accounts that Keycloak no longer has are removed, a batch at a time, and the ones that remain are
 * marked as checked, so the next run asks about the others (docs/features/invoicing/spec.md, F4).
 */
final class BillingDetailsOfDeletedAccountsTest extends TestCase
{
    public function testTheDetailsOfADeletedAccountAreRemovedAndTheOthersAreMarkedChecked(): void
    {
        $profiles = new InMemoryBillingProfiles(['alive', 'gone']);
        $cleanup = $this->cleanup($profiles, new FakeCustomerAccounts(['alive']));

        self::assertSame(1, $cleanup->forgetDeleted(10));

        self::assertSame(['gone' => '2026-12-08T10:00:00+00:00'], $profiles->forgotten);
        self::assertSame(['alive' => '2026-12-08T10:00:00+00:00'], $profiles->checked);
    }

    public function testOnlyTheBatchSizeIsAskedAboutAndTheNextRunContinuesWithTheOthers(): void
    {
        $profiles = new InMemoryBillingProfiles(['a', 'b', 'c']);
        $accounts = new FakeCustomerAccounts(['a', 'b', 'c']);
        $cleanup = $this->cleanup($profiles, $accounts);

        $cleanup->forgetDeleted(2);
        self::assertSame(['a', 'b'], $accounts->asked);

        $cleanup->forgetDeleted(2);
        self::assertSame(['a', 'b', 'c', 'a'], $accounts->asked, 'the one not asked yet goes first');
    }

    public function testAKeycloakThatDoesNotAnswerStopsTheRunAndKeepsTheDetails(): void
    {
        $profiles = new InMemoryBillingProfiles(['a', 'b']);
        $cleanup = $this->cleanup($profiles, new FakeCustomerAccounts(['a', 'b'], failOn: 'b'));

        try {
            $cleanup->forgetDeleted(10);
            self::fail('The run should stop.');
        } catch (\RuntimeException) {
        }

        self::assertSame([], $profiles->forgotten);
        self::assertSame(['a'], array_keys($profiles->checked));
    }

    public function testTheCommandReportsTheResultAndATimeoutOfKeycloakAsExitCodeTwo(): void
    {
        $profiles = new InMemoryBillingProfiles(['alive', 'gone']);
        $tester = $this->tester($profiles, new FakeCustomerAccounts(['alive']));

        self::assertSame(1, $tester->execute(['--batch-size' => '0']));
        self::assertSame([], $profiles->forgotten, 'a wrong batch size changes nothing');

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString('Removed the details of 1 deleted account.', $tester->getDisplay());

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('No deleted accounts with remembered details.', $tester->getDisplay());

        $failing = $this->tester(new InMemoryBillingProfiles(['a']), new FakeCustomerAccounts(['a'], failOn: 'a'));
        self::assertSame(ForgetDeletedAccountsCommand::ERROR, $failing->execute([]));
        self::assertStringContainsString('Keycloak does not answer', $failing->getDisplay());
    }

    private function cleanup(InMemoryBillingProfiles $profiles, FakeCustomerAccounts $accounts): BillingDetailsOfDeletedAccounts
    {
        return new BillingDetailsOfDeletedAccounts($profiles, $accounts, new class implements Clock {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-08T10:00:00+00:00');
            }
        });
    }

    private function tester(InMemoryBillingProfiles $profiles, FakeCustomerAccounts $accounts): CommandTester
    {
        $application = new Application();
        $application->addCommand(new ForgetDeletedAccountsCommand($this->cleanup($profiles, $accounts)));

        return new CommandTester($application->find('invoicing:forget-deleted-accounts'));
    }
}

final class FakeCustomerAccounts implements CustomerAccounts
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param list<string> $existing
     */
    public function __construct(private readonly array $existing, private readonly ?string $failOn = null)
    {
    }

    public function exists(string $customerId): bool
    {
        $this->asked[] = $customerId;
        if ($customerId === $this->failOn) {
            throw new \RuntimeException('Keycloak does not answer.');
        }

        return \in_array($customerId, $this->existing, true);
    }
}

final class InMemoryBillingProfiles implements BillingProfileRepository
{
    /** @var array<string, string> */
    public array $forgotten = [];
    /** @var array<string, string> */
    public array $checked = [];
    /** @var array<string, int> the order of the checks: the one never checked has 0 */
    private array $rank = [];
    private int $tick = 0;

    /**
     * @param list<string> $customers
     */
    public function __construct(private array $customers)
    {
        foreach ($customers as $customer) {
            $this->rank[$customer] = 0;
        }
    }

    public function find(string $customerId): ?BillingProfile
    {
        return null;
    }

    public function remember(string $customerId, BillingProfile $profile, \DateTimeImmutable $at): void
    {
    }

    public function rememberOrder(string $customerId, BillingProfile $profile, \DateTimeImmutable $placedAt): void
    {
    }

    public function forget(string $customerId, \DateTimeImmutable $at): void
    {
        $this->forgotten[$customerId] = $at->format(\DATE_ATOM);
        $this->customers = array_values(array_diff($this->customers, [$customerId]));
    }

    public function leastRecentlyChecked(int $limit): array
    {
        $customers = $this->customers;
        usort($customers, fn (string $a, string $b): int => [$this->rank[$a], $a] <=> [$this->rank[$b], $b]);

        return \array_slice($customers, 0, $limit);
    }

    public function markChecked(string $customerId, \DateTimeImmutable $at): void
    {
        $this->checked[$customerId] = $at->format(\DATE_ATOM);
        $this->rank[$customerId] = ++$this->tick;
    }
}
