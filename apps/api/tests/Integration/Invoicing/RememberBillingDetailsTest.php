<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Application\BillingDetailsOfDeletedAccounts;
use App\Invoicing\Application\Command\ChangeBillingDetails;
use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\CustomerAccounts;
use App\Invoicing\Application\Query\BillingDetailsView;
use App\Invoicing\Domain\BillingProfile;
use App\Invoicing\Domain\BillingProfileRepository;
use App\Invoicing\Infrastructure\Messaging\RememberBillingDetailsOnPlacement;
use App\Ordering\Application\Event\OrderPlaced;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The remembered billing details (docs/features/invoicing/spec.md, F4) from OrderPlaced on shop_test, rolled back after
 * each test: an order of a customer with other billing details remembers them, the last order wins, a repeat writes the
 * same, and an order processed late does not undo a newer order or a change or removal in the account. The details of
 * an account that Keycloak no longer has are removed by BillingDetailsOfDeletedAccounts and an OrderPlaced processed
 * after that does not bring them back.
 */
final class RememberBillingDetailsTest extends KernelTestCase
{
    private const string CUSTOMER = 'kc-billing-1';
    private const string COMPANY = '{"type":"company","name":"Firma Żółw sp. z o.o.","nip":"5260250274","street":"Długa 2","postalCode":"00-951","city":"Kraków"}';
    private const string PERSON = '{"type":"person","name":"Anna Nowak","nip":null,"street":"Krótka 3","postalCode":"30-001","city":"Kraków"}';

    public function testAnOrderOfACustomerRemembersItsDetailsAndARepeatWritesTheSame(): void
    {
        $orderId = $this->order(self::COMPANY, '2026-12-01 10:00:00+00');

        $this->placed($orderId);
        $this->placed($orderId);

        self::assertEquals(
            [['customer_id' => self::CUSTOMER, 'type' => 'company', 'name' => 'Firma Żółw sp. z o.o.', 'nip' => '5260250274', 'street' => 'Długa 2', 'postal_code' => '00-951', 'city' => 'Kraków', 'updated_at' => '2026-12-01 10:00:00+00']],
            $this->rows(),
        );
    }

    public function testTheLastOrderWinsInWhateverOrderTheEventsCome(): void
    {
        $older = $this->order(self::COMPANY, '2026-12-01 10:00:00+00');
        $newer = $this->order(self::PERSON, '2026-12-02 10:00:00+00');

        $this->placed($newer);
        $this->placed($older);

        $profile = $this->profiles()->find(self::CUSTOMER);
        self::assertNotNull($profile);
        self::assertSame(['person', 'Anna Nowak', null], [$profile->type, $profile->name, $profile->nip]);
    }

    public function testAnOrderProcessedLateDoesNotUndoAChangeOrRemovalInTheAccount(): void
    {
        $orderId = $this->order(self::COMPANY, '2026-12-01 10:00:00+00');
        $this->profiles()->remember(self::CUSTOMER, BillingProfile::stored('person', 'Ewa Konto', null, 'Nowa 1', '00-001', 'Warszawa'), new \DateTimeImmutable('2026-12-01 10:00:01+00'));

        $this->placed($orderId);
        self::assertSame('Ewa Konto', $this->profiles()->find(self::CUSTOMER)?->name);

        $this->profiles()->forget(self::CUSTOMER, new \DateTimeImmutable('2026-12-01 10:00:02+00'));
        $this->placed($orderId);
        self::assertNull($this->profiles()->find(self::CUSTOMER));
        self::assertSame([null, null, null, null, null, null], array_values(array_diff_key($this->rows()[0], ['customer_id' => true, 'updated_at' => true])), 'nothing personal is left after the removal');
    }

    public function testTheAccountWinsAnOrderPlacedInTheSameSecond(): void
    {
        // Both moments are whole seconds: a removal right after the placement has the same one.
        $orderId = $this->order(self::COMPANY, '2026-12-01 10:00:00+00');
        $this->profiles()->forget(self::CUSTOMER, new \DateTimeImmutable('2026-12-01 10:00:00+00'));

        $this->placed($orderId);
        self::assertNull($this->profiles()->find(self::CUSTOMER));

        $this->profiles()->remember(self::CUSTOMER, BillingProfile::stored('person', 'Ewa Konto', null, 'Nowa 1', '00-001', 'Warszawa'), new \DateTimeImmutable('2026-12-01 10:00:00+00'));
        $this->placed($orderId);
        self::assertSame('Ewa Konto', $this->profiles()->find(self::CUSTOMER)?->name);
    }

    public function testTheDetailsOfADeletedAccountAreRemovedAndALateOrderDoesNotBringThemBack(): void
    {
        $orderId = $this->order(self::COMPANY, '2026-12-01 10:00:00+00');
        $this->placed($orderId);
        self::assertNotNull($this->profiles()->find(self::CUSTOMER));
        self::assertSame([self::CUSTOMER], array_intersect([self::CUSTOMER], $this->profiles()->leastRecentlyChecked(1000000)));

        $removed = $this->cleanup(exists: false)->forgetDeleted(1000000);

        self::assertGreaterThanOrEqual(1, $removed);
        self::assertNull($this->profiles()->find(self::CUSTOMER));
        self::assertNotContains(self::CUSTOMER, $this->profiles()->leastRecentlyChecked(1000000), 'an emptied row is not asked about again');
        $this->placed($orderId);
        $this->placed($this->order(self::PERSON, '2026-12-01 10:00:05+00'));
        self::assertNull($this->profiles()->find(self::CUSTOMER), 'an order processed late does not recreate the details');
        self::assertSame([null, null, null, null, null, null], array_values(array_diff_key($this->rows()[0], ['customer_id' => true, 'updated_at' => true])));
    }

    public function testTheDetailsOfAnExistingAccountStayAndAreAskedAboutLast(): void
    {
        $this->placed($this->order(self::COMPANY, '2026-12-01 10:00:00+00'));

        $this->cleanup(exists: true)->forgetDeleted(1000000);

        self::assertNotNull($this->profiles()->find(self::CUSTOMER));
        $ids = $this->profiles()->leastRecentlyChecked(1000000);
        self::assertSame(self::CUSTOMER, end($ids), 'the account asked about just now goes to the end');
    }

    public function testTheAnswerOfAChangeInTheAccountIsTheStoredSetNotTheRequest(): void
    {
        // A write of a later moment (a concurrent change) wins over this change, so the answer shows the stored set.
        $this->profiles()->remember(self::CUSTOMER, BillingProfile::stored('person', 'Ewa Później', null, 'Nowa 1', '00-001', 'Warszawa'), new \DateTimeImmutable('+1 hour'));

        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        $view = $bus->dispatch(new ChangeBillingDetails(self::CUSTOMER, 'company', 'Firma Żółw sp. z o.o.', '5260250274', 'Długa 2', '00-951', 'Kraków'))->last(HandledStamp::class)?->getResult();

        self::assertInstanceOf(BillingDetailsView::class, $view);
        self::assertSame('Ewa Później', $this->profiles()->find(self::CUSTOMER)?->name);
        self::assertSame('Ewa Później', $view->name);
    }

    public function testAGuestAnOrderWithoutOtherDetailsAnOrderWithRemovedDataAndAnUnknownOneRememberNothing(): void
    {
        $this->profiles()->remember(self::CUSTOMER, BillingProfile::stored('person', 'Ewa Konto', null, 'Nowa 1', '00-001', 'Warszawa'), new \DateTimeImmutable('2026-11-01 10:00:00+00'));
        $connection = $this->connection();
        $guest = OrderingFixture::order($connection, placedAt: '2026-12-01 10:00:00+00');
        $connection->executeStatement('UPDATE ordering_order SET billing_details = CAST(? AS jsonb) WHERE id = ?', [self::COMPANY, $guest]);
        $removed = InvoicingFixture::shippedOrder($connection, billingDetails: self::COMPANY, customerId: self::CUSTOMER, personalDataRemoved: true);
        $connection->executeStatement('UPDATE ordering_order SET billing_details = NULL WHERE id = ?', [$removed]);

        foreach ([$guest, $this->order(null, '2026-12-02 10:00:00+00'), $removed, '0193a3c4-0000-7000-8000-000000000000'] as $orderId) {
            $this->placed($orderId);
        }

        self::assertSame('Ewa Konto', $this->profiles()->find(self::CUSTOMER)?->name);
        self::assertCount(1, $this->rows());
    }

    private function order(?string $billingDetails, string $placedAt): string
    {
        $connection = $this->connection();
        $orderId = OrderingFixture::order($connection, customerId: self::CUSTOMER, placedAt: $placedAt);
        $connection->executeStatement('UPDATE ordering_order SET billing_details = CAST(? AS jsonb) WHERE id = ?', [$billingDetails, $orderId]);

        return $orderId;
    }

    private function cleanup(bool $exists): BillingDetailsOfDeletedAccounts
    {
        $accounts = new class($exists) implements CustomerAccounts {
            public function __construct(private readonly bool $exists)
            {
            }

            public function exists(string $customerId): bool
            {
                return $this->exists;
            }
        };
        $clock = new class implements Clock {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable();
            }
        };

        return new BillingDetailsOfDeletedAccounts($this->profiles(), $accounts, $clock);
    }

    private function placed(string $orderId): void
    {
        $subscriber = self::getContainer()->get(RememberBillingDetailsOnPlacement::class);
        self::assertInstanceOf(RememberBillingDetailsOnPlacement::class, $subscriber);
        $subscriber(new OrderPlaced($orderId, new \DateTimeImmutable()));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT customer_id, type, name, nip, street, postal_code, city, to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') || '+00' AS updated_at FROM invoicing_billing_profile WHERE customer_id = ?",
            [self::CUSTOMER],
        );
    }

    private function profiles(): BillingProfileRepository
    {
        $profiles = self::getContainer()->get(BillingProfileRepository::class);
        self::assertInstanceOf(BillingProfileRepository::class, $profiles);

        return $profiles;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
