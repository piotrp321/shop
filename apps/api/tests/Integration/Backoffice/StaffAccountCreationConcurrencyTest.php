<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AccessChange;
use App\Backoffice\Application\Staff\CreateStaffAccount;
use App\Backoffice\Application\Staff\StartStaffAccountCreation;
use App\Backoffice\Infrastructure\Staff\KeycloakRealmApi;
use App\Backoffice\Infrastructure\Staff\KeycloakStaffAccounts;
use App\Shared\Infrastructure\Keycloak\KeycloakAdminSession;
use App\Tests\Integration\DemoData\KeycloakTestRealms;
use App\Tests\Integration\Inventory\Concurrency\ConcurrentCommands;
use App\Tests\Integration\Inventory\Concurrency\Outcome;
use App\Tests\Support\InMemory\InMemoryStaffDirectory;
use App\Tests\Support\Monotonic;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The same request sent several times at once (docs/features/staff-admin/spec.md, "Zakładanie konta"), each a process
 * of its own on its own connection (ConcurrentCommands), as the controller sends it: the start, then the creation. All
 * of them talk to one temporary realm of Keycloak, so they share the account and its conflicts as two pods of the API
 * do: none answers that the username is taken, one creates the account, its access is written once, and the realm
 * sends one invitation.
 */
final class StaffAccountCreationConcurrencyTest extends KernelTestCase
{
    private const int PARTICIPANTS = 6;
    /** Microseconds between the starts of the participants. */
    private const int STEP = 60_000;
    private const string SECRET = 'staff-creation-concurrency-secret';

    private Connection $control;
    private HttpClientInterface $http;
    private KeycloakAdminSession $master;
    private string $realm;
    private ?string $accountId = null;

    protected function setUp(): void
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
        $this->control->executeStatement("SET lock_timeout = '10s'");

        $this->http = HttpClient::create();
        $this->master = KeycloakTestRealms::admin($this->http);
        $this->realm = 'backoffice-test-'.bin2hex(random_bytes(5));
        self::assertSame(201, $this->master->request('POST', '', ['json' => $this->representation()])->getStatusCode(), 'POST realm');
    }

    protected function tearDown(): void
    {
        $this->master->request('DELETE', '/'.$this->realm)->getStatusCode();
        if (null !== $this->accountId) {
            $this->control->executeStatement('DELETE FROM backoffice_access_change WHERE subject_id = ?', [$this->accountId]);
            $this->control->executeStatement('DELETE FROM backoffice_staff_role WHERE staff_id = ?', [$this->accountId]);
            $this->control->executeStatement('DELETE FROM backoffice_staff_access WHERE staff_id = ?', [$this->accountId]);
            $this->control->executeStatement('DELETE FROM backoffice_staff_creation WHERE staff_id = ?', [$this->accountId]);
        }
        $this->control->close();
        parent::tearDown();
    }

    public function testTheSameRequestAtOnceCreatesOneAccountWithItsAccessAndOneInvitation(): void
    {
        $email = $this->realm.'@example.com';
        $command = new CreateStaffAccount(new AccessActor(Uuid::v7()->toRfc4122(), 'admin', true, []), Uuid::v4()->toRfc4122(), 'jan.rownolegly', 'Jan', 'Równoległy', $email, [], ['orders.view']);
        $this->accountId = $command->id;
        $realm = $this->realm;
        $participant = static fn (int $delay): \Closure => static function (ContainerInterface $container) use ($command, $realm, $delay): array {
            // The adapter of Keycloak on the temporary realm in place of the in-memory directory of the test env.
            $container->set(InMemoryStaffDirectory::class, new KeycloakStaffAccounts(new KeycloakRealmApi(
                KeycloakAdminSession::serviceAccount(HttpClient::create(), KeycloakTestRealms::url(), $realm, 'backoffice-api', self::SECRET),
                $realm,
            )));
            $bus = $container->get('command.bus');
            \assert($bus instanceof MessageBusInterface);
            // Spread over the time of a call to Keycloak: later requests start while the account is being created or
            // after it exists, before its access does.
            usleep($delay);
            $bus->dispatch(new StartStaffAccountCreation($command));

            return ['created' => $bus->dispatch($command)->last(HandledStamp::class)?->getResult()];
        };

        $outcomes = ConcurrentCommands::run($this->control, array_map($participant, range(0, (self::PARTICIPANTS - 1) * self::STEP, self::STEP)));

        $message = json_encode($outcomes, \JSON_THROW_ON_ERROR);
        self::assertSame(array_fill(0, self::PARTICIPANTS, Outcome::SUCCESS), array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $message.': no false conflict');
        self::assertSame(1, \count(array_filter($outcomes, static fn (Outcome $outcome): bool => true === ($outcome->result['created'] ?? null))), $message.': one created the account, the others are retries');
        self::assertCount(1, $this->master->request('GET', '/'.$this->realm.'/users', ['query' => ['username' => 'jan.rownolegly', 'exact' => 'true']])->toArray());
        self::assertSame(1, $this->control->fetchOne(
            'SELECT count(*) FROM backoffice_access_change WHERE subject_type = ? AND subject_id = ? AND action = ?',
            [AccessChange::STAFF, $command->id, AccessChange::ACCOUNT_CREATED],
        ));
        self::assertSame(['["orders.view"]', 1], array_values($this->control->fetchAssociative('SELECT permissions, version FROM backoffice_staff_access WHERE staff_id = ?', [$command->id]) ?: []));
        self::assertTrue($this->control->fetchOne('SELECT completed_at IS NOT NULL FROM backoffice_staff_creation WHERE staff_id = ?', [$command->id]));
        self::assertSame(1, $this->invitationsTo($email), 'One invitation from the realm.');
    }

    /**
     * Waits for the first message, then a moment longer for a second one that should not come.
     */
    private function invitationsTo(string $email): int
    {
        $deadline = Monotonic::seconds() + 15;
        do {
            $count = $this->messagesTo($email);
            if ($count > 0) {
                break;
            }
            usleep(200_000);
        } while (Monotonic::seconds() < $deadline);
        usleep(1_000_000);

        return $this->messagesTo($email);
    }

    private function messagesTo(string $email): int
    {
        $found = $this->http->request('GET', 'http://mailpit:8025/api/v1/search', ['query' => ['query' => 'to:'.$email]])->toArray();

        return \is_int($found['messages_count'] ?? null) ? $found['messages_count'] : 0;
    }

    /**
     * The least of the realm backoffice the creation needs (as KeycloakStaffDirectoryTest): the Mailpit of the stack,
     * unique addresses and the service account of the API.
     *
     * @return array<string, mixed>
     */
    private function representation(): array
    {
        return [
            'realm' => $this->realm,
            'enabled' => true,
            'smtpServer' => ['host' => 'mailpit', 'port' => '1025', 'from' => 'panel@example.com', 'auth' => 'false', 'ssl' => 'false', 'starttls' => 'false'],
            'duplicateEmailsAllowed' => false,
            'roles' => ['realm' => [['name' => 'admin'], ['name' => 'totp-exempt']]],
            'groups' => [['name' => 'panel-test-accounts', 'path' => '/panel-test-accounts']],
            'clients' => [[
                'clientId' => 'backoffice-api', 'publicClient' => false, 'secret' => self::SECRET, 'serviceAccountsEnabled' => true,
                'standardFlowEnabled' => false, 'directAccessGrantsEnabled' => false,
                // As in the realm file: without the audience of the admin API, Keycloak refuses the token (401).
                'defaultClientScopes' => ['kc-admin-api'],
            ]],
            'users' => [[
                'username' => 'service-account-backoffice-api', 'enabled' => true, 'serviceAccountClientId' => 'backoffice-api',
                'clientRoles' => ['realm-management' => ['view-users', 'query-users', 'manage-users', 'manage-realm']],
            ]],
        ];
    }
}
