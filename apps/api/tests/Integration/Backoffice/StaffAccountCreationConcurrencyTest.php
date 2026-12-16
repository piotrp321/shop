<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AccessChange;
use App\Backoffice\Application\Staff\CreateStaffAccount;
use App\Tests\Integration\Inventory\Concurrency\ConcurrentCommands;
use App\Tests\Integration\Inventory\Concurrency\Outcome;
use App\Tests\Support\InMemory\InMemoryStaffDirectory;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * Step 4 of the creation (docs/features/staff-admin/spec.md): the same request sent several times at once, each a
 * process of its own on its own connection (ConcurrentCommands). Every participant gets its account from Keycloak (the
 * in-memory one of its process), so all of them reach the lock of changes of access; the history row of the creation,
 * read under that lock, lets only the first write the access and the history and send the invitation.
 */
final class StaffAccountCreationConcurrencyTest extends KernelTestCase
{
    private const int PARTICIPANTS = 4;

    private Connection $control;
    private string $actorId;
    private ?string $accountId = null;

    protected function setUp(): void
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
        $this->control->executeStatement("SET lock_timeout = '10s'");
        $this->actorId = Uuid::v7()->toRfc4122();
    }

    protected function tearDown(): void
    {
        if (null !== $this->accountId) {
            $this->control->executeStatement('DELETE FROM backoffice_access_change WHERE subject_id = ?', [$this->accountId]);
            $this->control->executeStatement('DELETE FROM backoffice_staff_role WHERE staff_id = ?', [$this->accountId]);
            $this->control->executeStatement('DELETE FROM backoffice_staff_access WHERE staff_id = ?', [$this->accountId]);
        }
        $this->control->close();
        parent::tearDown();
    }

    public function testTheSameRequestAtOnceCreatesTheAccessOnceAndSendsOneInvitation(): void
    {
        $command = new CreateStaffAccount(new AccessActor($this->actorId, 'admin', true, []), Uuid::v4()->toRfc4122(), 'jan.rownolegly', 'Jan', 'Równoległy', 'jan.rownolegly@example.com', [], ['orders.view']);
        $this->accountId = $command->id;
        $participant = static function (ContainerInterface $container) use ($command): array {
            $directory = $container->get(InMemoryStaffDirectory::class);
            $bus = $container->get('command.bus');
            \assert($directory instanceof InMemoryStaffDirectory && $bus instanceof MessageBusInterface);
            $directory->reset();
            $created = $bus->dispatch($command)->last(HandledStamp::class)?->getResult();

            return ['created' => $created, 'invitations' => \count(array_filter($directory->calls, static fn (string $call): bool => str_starts_with($call, 'sendInvitation ')))];
        };

        $outcomes = ConcurrentCommands::run($this->control, array_fill(0, self::PARTICIPANTS, $participant));

        $message = json_encode($outcomes, \JSON_THROW_ON_ERROR);
        self::assertSame(array_fill(0, self::PARTICIPANTS, Outcome::SUCCESS), array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $message);
        self::assertSame(1, array_sum(array_map(static fn (Outcome $outcome): int => \is_int($outcome->result['invitations'] ?? null) ? $outcome->result['invitations'] : 0, $outcomes)), $message.': one invitation');
        self::assertSame(1, \count(array_filter($outcomes, static fn (Outcome $outcome): bool => true === ($outcome->result['created'] ?? null))), $message.': one creation, the others are retries');
        self::assertSame(1, $this->control->fetchOne(
            'SELECT count(*) FROM backoffice_access_change WHERE subject_type = ? AND subject_id = ? AND action = ?',
            [AccessChange::STAFF, $command->id, AccessChange::ACCOUNT_CREATED],
        ));
        self::assertSame(['["orders.view"]', 1], array_values($this->control->fetchAssociative('SELECT permissions, version FROM backoffice_staff_access WHERE staff_id = ?', [$command->id]) ?: []));
    }
}
