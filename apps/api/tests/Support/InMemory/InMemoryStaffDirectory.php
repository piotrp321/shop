<?php

declare(strict_types=1);

namespace App\Tests\Support\InMemory;

use App\Backoffice\Application\Port\LoginPolicy;
use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffAccountNotFound;
use App\Backoffice\Application\Staff\StaffAccountPage;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;
use App\Backoffice\Application\Staff\StaffPerson;

/**
 * The staff accounts and the login policy of the realm backoffice in memory: the ports of the staff module in the
 * tests (config/services.yaml, when@test), which never reach the Keycloak of the stack. Records every call in order
 * (the operation and its account) and fails a chosen one with the outage of Keycloak, so a test can check the order
 * of the steps and what a failure in the middle leaves. The state is the process's, not the instance's: a functional
 * test sends requests to rebooted kernels, each with its own instance, so a test calls reset() first.
 */
final class InMemoryStaffDirectory implements StaffAccounts, LoginPolicy
{
    /** @var array<string, StaffAccount> */
    private static array $accounts = [];
    private static bool $required = true;
    /** @var list<string> */
    private static array $recorded = [];
    private static ?string $failing = null;
    private static int $failingFrom = 1;
    private static ?\Throwable $failure = null;
    /** @var array<string, int> */
    private static array $counts = [];

    /** @var list<string> the calls in order, e.g. `requireTotp true`, `endSessionsOf <id>` */
    public array $calls {
        get => self::$recorded;
        set {
            self::$recorded = $value;
        }
    }

    public function add(StaffAccount $account): void
    {
        self::$accounts[$account->id] = $account;
    }

    /**
     * The calls named so (e.g. `endAllSessions`, `requireTotp`, `*` for any), from the given one on, fail like an
     * unreachable Keycloak, or with the given failure.
     */
    public function failOn(?string $call, int $from = 1, ?\Throwable $failure = null): void
    {
        self::$failing = $call;
        self::$failingFrom = $from;
        self::$failure = $failure;
        self::$counts = [];
    }

    public function reset(): void
    {
        self::$accounts = [];
        self::$required = true;
        self::$recorded = [];
        self::$failing = null;
        self::$failingFrom = 1;
        self::$failure = null;
        self::$counts = [];
    }

    public function page(?string $search, int $first, int $max): StaffAccountPage
    {
        $this->call('page');
        $matching = array_values(array_filter(
            self::$accounts,
            // As Keycloak: a part of the login, the names or the e-mail, without regard to case.
            static fn (StaffAccount $account): bool => null === $search || [] !== array_filter(
                [$account->username, $account->firstName, $account->lastName, $account->email],
                static fn (?string $text): bool => null !== $text && str_contains(mb_strtolower($text), mb_strtolower($search)),
            ),
        ));
        usort($matching, static fn (StaffAccount $a, StaffAccount $b): int => $a->username <=> $b->username);

        return new StaffAccountPage(\array_slice($matching, $first, $max), \count($matching));
    }

    public function find(string $id): StaffAccount
    {
        $this->call('find');

        return self::$accounts[$id] ?? throw new StaffAccountNotFound();
    }

    public function directory(): array
    {
        $this->call('directory');
        $people = array_map(
            static fn (StaffAccount $a): StaffPerson => new StaffPerson($a->id, $a->username, $a->firstName, $a->lastName, $a->email, $a->enabled),
            array_values(self::$accounts),
        );
        usort($people, static fn (StaffPerson $a, StaffPerson $b): int => $a->username <=> $b->username);

        return $people;
    }

    public function superAdminIds(): array
    {
        $this->call('superAdminIds');

        return array_values(array_map(
            static fn (StaffAccount $a): string => $a->id,
            array_filter(self::$accounts, static fn (StaffAccount $a): bool => $a->superAdmin),
        ));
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
        isset(self::$accounts[$id]) || throw new StaffAccountNotFound();
    }

    public function clearPendingTotpSetup(?string $id): void
    {
        $this->call('clearPendingTotpSetup', $id);
        null === $id || isset(self::$accounts[$id]) || throw new StaffAccountNotFound();
    }

    public function totpRequired(): bool
    {
        $this->call('totpRequired');

        return self::$required;
    }

    public function requireTotp(bool $required): void
    {
        $this->call('requireTotp', $required ? 'true' : 'false');
        self::$required = $required;
    }

    public function endAllSessions(): void
    {
        $this->call('endAllSessions');
    }

    private function call(string $name, ?string $argument = null): void
    {
        self::$recorded[] = null === $argument ? $name : $name.' '.$argument;
        $count = self::$counts[$name] = (self::$counts[$name] ?? 0) + 1;
        if ((self::$failing === $name || '*' === self::$failing) && $count >= self::$failingFrom) {
            throw self::$failure ?? new StaffDirectoryUnavailable('Keycloak of the test does not answer.');
        }
    }

    private function change(string $id, ?bool $totpExempt = null, ?bool $totpConfigured = null): void
    {
        $account = self::$accounts[$id] ?? throw new StaffAccountNotFound();
        self::$accounts[$id] = new StaffAccount(
            $account->id,
            $account->username,
            $account->firstName,
            $account->lastName,
            $account->email,
            $account->enabled,
            $account->superAdmin,
            $totpConfigured ?? $account->totpConfigured,
            $totpExempt ?? $account->totpExempt,
            $account->testAccount,
        );
    }
}
