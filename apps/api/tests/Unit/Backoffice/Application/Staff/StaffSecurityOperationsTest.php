<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AccessChange;
use App\Backoffice\Application\Access\StaffAccessStore;
use App\Backoffice\Application\Access\StaffDominance;
use App\Backoffice\Application\Command\ClearPendingTotpSetup;
use App\Backoffice\Application\Command\ClearPendingTotpSetupHandler;
use App\Backoffice\Application\Command\EndStaffSessions;
use App\Backoffice\Application\Command\EndStaffSessionsHandler;
use App\Backoffice\Application\Command\GrantTotpExemption;
use App\Backoffice\Application\Command\GrantTotpExemptionHandler;
use App\Backoffice\Application\Command\ResetTotp;
use App\Backoffice\Application\Command\ResetTotpHandler;
use App\Backoffice\Application\Command\RevokeTotpExemption;
use App\Backoffice\Application\Command\RevokeTotpExemptionHandler;
use App\Backoffice\Application\Command\SetTotpRequired;
use App\Backoffice\Application\Command\SetTotpRequiredHandler;
use App\Backoffice\Application\Security\StaffPermissionSet;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use App\Shared\Application\Audit\AuditChange;
use App\Tests\Support\Audit\RecordingAuditTrail;
use App\Tests\Support\InMemory\InMemoryStaffDirectory;
use App\Tests\Unit\Ordering\SpyLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The order of the steps of the security operations on the staff accounts and what a failure of each step leaves
 * (docs/features/admin-totp/spec.md, T6, T7, T10): the steps a request cannot cheaply force against the in-memory
 * directory of the functional tests.
 */
final class StaffSecurityOperationsTest extends TestCase
{
    private const string ACTOR = '11111111-1111-4111-8111-111111111111';
    private const string TARGET = '22222222-2222-4222-8222-222222222222';

    private InMemoryStaffDirectory $directory;
    private SpyLogger $logger;
    private StaffDominance $dominance;
    private RecordingAuditTrail $audit;

    protected function setUp(): void
    {
        $this->audit = new RecordingAuditTrail();
        $this->directory = new InMemoryStaffDirectory();
        $this->directory->reset();
        $this->directory->add(new StaffAccount(self::TARGET, 'jan', 'Jan', 'Nowak', 'jan@example.com', true, false, true, false, false));
        $this->logger = new SpyLogger();
        // The actor is a superadministrator and the target has no permission: the rule of dominance lets every operation through.
        $permissions = self::createStub(StaffPermissionsSource::class);
        $permissions->method('of')->willReturn(StaffPermissionSet::none());
        $this->dominance = new StaffDominance($this->directory, self::createStub(StaffAccessStore::class), $permissions);
    }

    public function testTheRequirementEndsEverySessionBeforeAndAfterTheChange(): void
    {
        $this->directory->requireTotp(false);
        $this->directory->calls = [];

        $this->setTotpRequired(true);

        self::assertSame(['totpRequired', 'endAllSessions', 'requireTotp true', 'endAllSessions'], $this->directory->calls);
        self::assertTrue($this->directory->totpRequired());
    }

    public function testARequirementAlreadyOnRunsTheSameStepsSoARetryIsAPlainResend(): void
    {
        $this->setTotpRequired(true);

        self::assertSame(['totpRequired', 'endAllSessions', 'requireTotp true', 'endAllSessions'], $this->directory->calls);
    }

    public function testTurningTheRequirementOffEndsNoSessionButClearsThePendingTotpSetupOfEveryAccount(): void
    {
        $this->setTotpRequired(false);

        self::assertSame(['totpRequired', 'requireTotp false', 'clearPendingTotpSetup'], $this->directory->calls);
        self::assertSame(['stop_requiring_totp', 'clear_pending_totp_setup'], array_map(static fn (array $record): mixed => $record[2]['operation'] ?? null, $this->logger->records));
        self::assertFalse($this->directory->totpRequired());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failingSteps(): iterable
    {
        // A flow of an unknown state: nobody is logged out.
        yield 'the read of the state' => ['totpRequired'];
        yield 'the first end of the sessions' => ['endAllSessions'];
        yield 'the change' => ['requireTotp'];
    }

    #[DataProvider('failingSteps')]
    public function testAFailureBeforeTheChangeLeavesTheRequirementOff(string $step): void
    {
        $this->directory->requireTotp(false);
        $this->directory->calls = [];
        $this->directory->failOn($step);

        $this->expectFailure(fn () => $this->setTotpRequired(true));

        $this->directory->failOn(null);
        self::assertFalse($this->directory->totpRequired());
        self::assertSame(['warning', 'staff_security_operation', ['actor' => self::ACTOR, 'operation' => 'require_totp', 'target' => null, 'result' => 'failed']], $this->logger->records[0]);
    }

    public function testAFailureOfTheLastEndOfTheSessionsLeavesTheRequirementOnWithItsEntry(): void
    {
        $this->directory->requireTotp(false);
        $this->directory->failOn('endAllSessions', from: 2);

        $this->expectFailure(fn () => $this->setTotpRequired(true));

        $this->directory->failOn(null);
        self::assertTrue($this->directory->totpRequired());
        self::assertSame([[AuditChange::UPDATED, ['totpRequired' => false], ['totpRequired' => true]]], array_map(
            static fn (AuditChange $change): array => [$change->action, $change->before, $change->after],
            $this->audit->changes,
        ));
    }

    public function testARequirementAlreadyOnHasNoEntry(): void
    {
        $this->setTotpRequired(true);

        self::assertSame([true], array_map(static fn (AuditChange $change): bool => $change->changesNothing(), $this->audit->changes));
    }

    public function testTheRevocationOfTheExemptionEndsTheSessionsOfTheAccountAfterIt(): void
    {
        new RevokeTotpExemptionHandler($this->directory, new StaffSecurityLog($this->logger), $this->dominance, $this->audit)(new RevokeTotpExemption($this->actor(), self::TARGET));
        $this->endSessions(self::TARGET);

        self::assertSame(['find', 'revokeTotpExemption '.self::TARGET, 'endSessionsOf '.self::TARGET], $this->directory->calls);
    }

    public function testTheResetEndsTheSessionsOfTheAccountAfterIt(): void
    {
        new ResetTotpHandler($this->directory, new StaffSecurityLog($this->logger), $this->dominance, $this->audit)(new ResetTotp($this->actor(), self::TARGET));
        $this->endSessions(self::TARGET);

        self::assertSame(['find', 'removeTotp '.self::TARGET, 'endSessionsOf '.self::TARGET], $this->directory->calls);
        // A second reset finds no TOTP: the entry says the state read before it.
        new ResetTotpHandler($this->directory, new StaffSecurityLog($this->logger), $this->dominance, $this->audit)(new ResetTotp($this->actor(), self::TARGET));
        self::assertSame([
            [self::TARGET, 'Jan Nowak', 'totp_reset', ['totp' => true], ['totp' => false]],
            [self::TARGET, 'Jan Nowak', 'totp_reset', ['totp' => false], ['totp' => false]],
        ], array_map(
            static fn (AuditChange $change): array => [$change->resourceId, $change->resourceLabel, $change->action, $change->before, $change->after],
            $this->audit->changes,
        ));
        self::assertFalse($this->directory->find(self::TARGET)->totpConfigured);
        self::assertFalse($this->directory->find(self::TARGET)->totpExempt);
    }

    public function testTheGrantEndsNoSession(): void
    {
        $this->grant();

        self::assertSame(['find', 'grantTotpExemption '.self::TARGET, 'clearPendingTotpSetup '.self::TARGET], $this->directory->calls);
        self::assertTrue($this->directory->find(self::TARGET)->totpConfigured);
    }

    public function testAGrantToAnAccountAlreadyExemptAndARevocationFromOneNotExemptHaveNoEntry(): void
    {
        $this->grant();
        $this->grant();
        new RevokeTotpExemptionHandler($this->directory, new StaffSecurityLog($this->logger), $this->dominance, $this->audit)(new RevokeTotpExemption($this->actor(), self::TARGET));
        new RevokeTotpExemptionHandler($this->directory, new StaffSecurityLog($this->logger), $this->dominance, $this->audit)(new RevokeTotpExemption($this->actor(), self::TARGET));

        self::assertSame(2, $this->audit->noChanges);
        self::assertSame([[AccessChange::TOTP_EXEMPTION_GRANTED, 'Jan Nowak'], [AccessChange::TOTP_EXEMPTION_REVOKED, 'Jan Nowak']], array_map(
            static fn (AuditChange $change): array => [$change->action, $change->resourceLabel],
            $this->audit->changes,
        ));
    }

    public function testEachOperationIsLoggedWithItsActorTargetAndResult(): void
    {
        new GrantTotpExemptionHandler($this->directory, new StaffSecurityLog($this->logger), $this->dominance, $this->audit)(new GrantTotpExemption($this->actor(), self::TARGET));
        $this->directory->failOn('endSessionsOf');
        new ResetTotpHandler($this->directory, new StaffSecurityLog($this->logger), $this->dominance, $this->audit)(new ResetTotp($this->actor(), self::TARGET));
        $this->expectFailure(fn () => $this->endSessions(self::TARGET));

        self::assertSame([
            ['info', 'staff_security_operation', ['actor' => self::ACTOR, 'operation' => 'grant_totp_exemption', 'target' => self::TARGET, 'result' => 'done']],
            ['info', 'staff_security_operation', ['actor' => self::ACTOR, 'operation' => 'reset_totp', 'target' => self::TARGET, 'result' => 'done']],
            ['warning', 'staff_security_operation', ['actor' => self::ACTOR, 'operation' => 'end_sessions', 'target' => self::TARGET, 'result' => 'failed']],
        ], $this->logger->records);
        // The removed TOTP keeps its entry: only the sessions are left to end by a retry.
        self::assertSame(['totp_exemption_granted', 'totp_reset'], array_map(static fn (AuditChange $change): string => $change->action, $this->audit->changes));
    }

    private function actor(): AccessActor
    {
        return new AccessActor(self::ACTOR, 'Administrator', true, []);
    }

    /**
     * The commands of the request, as its controller sends them: the change, then the end of the sessions it needs.
     */
    private function setTotpRequired(bool $required): void
    {
        new SetTotpRequiredHandler($this->directory, new StaffSecurityLog($this->logger), $this->audit)(new SetTotpRequired(self::ACTOR, $required));
        if ($required) {
            $this->endSessions(null);
        } else {
            new ClearPendingTotpSetupHandler($this->directory, new StaffSecurityLog($this->logger))(new ClearPendingTotpSetup(self::ACTOR, null));
        }
    }

    /**
     * The grant as its controller sends it: the exemption, then the clearing of the pending setup of the account.
     */
    private function grant(): void
    {
        new GrantTotpExemptionHandler($this->directory, new StaffSecurityLog($this->logger), $this->dominance, $this->audit)(new GrantTotpExemption($this->actor(), self::TARGET));
        new ClearPendingTotpSetupHandler($this->directory, new StaffSecurityLog($this->logger))(new ClearPendingTotpSetup(self::ACTOR, self::TARGET));
    }

    private function endSessions(?string $staffId): void
    {
        new EndStaffSessionsHandler($this->directory, $this->directory, new StaffSecurityLog($this->logger))(new EndStaffSessions(self::ACTOR, $staffId));
    }

    private function expectFailure(\Closure $operation): void
    {
        try {
            $operation();
            self::fail('The operation did not fail.');
        } catch (StaffDirectoryUnavailable) {
        }
    }
}
