<?php

declare(strict_types=1);

namespace App\Tests\Support\InMemory;

use App\Backoffice\Application\Port\LoginPolicy;
use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffAccountNotFound;
use App\Backoffice\Application\Staff\StaffAccountPage;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;

/**
 * The staff accounts and the login policy of the realm backoffice in memory: the ports of the staff module in the
 * tests (config/services.yaml, when@test), which never reach the Keycloak of the stack. Records every call in order
 * (the operation and its account) and fails a chosen one with the outage of Keycloak, so a test can check the order
 * of the steps and what a failure in the middle leaves.
 */
final class InMemoryStaffDirectory implements StaffAccounts, LoginPolicy
{
    /** @var array<string, StaffAccount> */
    private array $accounts = [];
    private bool $totpRequired = true;
    /** @var list<string> */
    public array $calls = [];
    private ?string $failing = null;
    private int $failingFrom = 1;
    /** @var array<string, int> */
    private array $counts = [];

    public function add(StaffAccount $account): void
    {
        $this->accounts[$account->id] = $account;
    }

    /**
     * The calls named so (e.g. `endAllSessions`, `requireTotp`, `*` for any), from the given one on, fail like an
     * unreachable Keycloak.
     */
    public function failOn(?string $call, int $from = 1): void
    {
        $this->failing = $call;
        $this->failingFrom = $from;
        $this->counts = [];
    }

    public function reset(): void
    {
        $this->accounts = [];
        $this->totpRequired = true;
        $this->calls = [];
        $this->failing = null;
        $this->counts = [];
    }

    public function page(?string $search, int $first, int $max): StaffAccountPage
    {
        $this->call('page');
        $matching = array_values(array_filter(
            $this->accounts,
            static fn (StaffAccount $account): bool => null === $search || str_contains($account->username, mb_strtolower($search)),
        ));
        usort($matching, static fn (StaffAccount $a, StaffAccount $b): int => $a->username <=> $b->username);

        return new StaffAccountPage(\array_slice($matching, $first, $max), \count($matching));
    }

    public function find(string $id): StaffAccount
    {
        $this->call('find');

        return $this->accounts[$id] ?? throw new StaffAccountNotFound();
    }

    public function grantTotpExemption(string $id): void
    {
        $this->call('grantTotpExemption', $id);
        $this->change($id, totpExempt: true);
    }

    public function revokeTotpExemption(string $id): void
    {
        $this->call('revokeTotpExemption', $id);
        $this->change($id, totpExempt: false);
    }

    public function removeTotp(string $id): void
    {
        $this->call('removeTotp', $id);
        $this->change($id, totpConfigured: false);
    }

    public function endSessionsOf(string $id): void
    {
        $this->call('endSessionsOf', $id);
        isset($this->accounts[$id]) || throw new StaffAccountNotFound();
    }

    public function totpRequired(): bool
    {
        $this->call('totpRequired');

        return $this->totpRequired;
    }

    public function requireTotp(bool $required): void
    {
        $this->call('requireTotp', $required ? 'true' : 'false');
        $this->totpRequired = $required;
    }

    public function endAllSessions(): void
    {
        $this->call('endAllSessions');
    }

    private function call(string $name, ?string $argument = null): void
    {
        $this->calls[] = null === $argument ? $name : $name.' '.$argument;
        $count = $this->counts[$name] = ($this->counts[$name] ?? 0) + 1;
        if (($name === $this->failing || '*' === $this->failing) && $count >= $this->failingFrom) {
            throw new StaffDirectoryUnavailable('Keycloak of the test does not answer.');
        }
    }

    private function change(string $id, ?bool $totpExempt = null, ?bool $totpConfigured = null): void
    {
        $account = $this->accounts[$id] ?? throw new StaffAccountNotFound();
        $this->accounts[$id] = new StaffAccount(
            $account->id,
            $account->username,
            $account->firstName,
            $account->lastName,
            $account->email,
            $account->enabled,
            $account->staffRoles,
            $totpConfigured ?? $account->totpConfigured,
            $totpExempt ?? $account->totpExempt,
            $account->testAccount,
        );
    }
}
