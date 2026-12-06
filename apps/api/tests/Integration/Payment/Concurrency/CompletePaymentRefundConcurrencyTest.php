<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment\Concurrency;

use App\Payment\Application\Command\CompletePaymentRefund;
use App\Payment\Domain\PaymentRefundNotPending;
use App\Tests\Integration\Inventory\Concurrency\ConcurrentCommands;
use App\Tests\Integration\Inventory\Concurrency\Outcome;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Two staff members mark the same refund of a payment as done at once, each in a process of its own on its own
 * connection (ConcurrentCommands), 5 rounds: exactly one completion is stored, the other is refused, and the row keeps
 * the staff member of the one that succeeded. The rows commit, so they are deleted after the test.
 */
final class CompletePaymentRefundConcurrencyTest extends KernelTestCase
{
    private const int ROUNDS = 5;

    private Connection $control;
    /** @var list<string> */
    private array $payments = [];

    protected function setUp(): void
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
        $this->control->executeStatement("SET lock_timeout = '10s'");
    }

    protected function tearDown(): void
    {
        if ([] !== $this->payments) {
            $this->control->executeStatement('DELETE FROM payment_payment WHERE id IN (?)', [$this->payments], [ArrayParameterType::STRING]);
        }
        $this->control->close();
        parent::tearDown();
    }

    public function testOfTwoCompletionsAtOnceExactlyOneIsStored(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $payment = $this->paymentToRefund();

            $outcomes = ConcurrentCommands::run($this->control, [
                new CompletePaymentRefund($payment, 'Przelew A', 'kc-staff-a', 'anna'),
                new CompletePaymentRefund($payment, 'Przelew B', 'kc-staff-b', 'jan'),
            ]);

            $kinds = array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes);
            sort($kinds);
            self::assertSame([PaymentRefundNotPending::class, Outcome::SUCCESS], $kinds, 'round '.$round);
            $winner = Outcome::SUCCESS === $outcomes[0]->kind ? ['kc-staff-a', 'anna', 'Przelew A'] : ['kc-staff-b', 'jan', 'Przelew B'];
            self::assertSame($winner, $this->control->fetchNumeric('SELECT refund_completed_by_staff_id, refund_completed_by_username, refund_note FROM payment_payment WHERE id = ?', [$payment]) ?: [], 'round '.$round);
        }
    }

    private function paymentToRefund(): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->control->insert('payment_payment', [
            'id' => $id,
            'order_id' => Uuid::v7()->toRfc4122(),
            'provider' => 'demo-transfer',
            'amount' => 1_230,
            'currency' => 'PLN',
            'status' => 'succeeded',
            'provider_payment_id' => 'tx_'.$id,
            'redirect_url' => 'http://localhost/pay/'.$id,
            'idempotency_key' => 'refund-race-'.$id,
            'request_fingerprint' => str_repeat('a', 64),
            'created_at' => '2026-11-05 12:00:00+00:00',
            'completed_at' => '2026-11-05 12:11:00+00:00',
            'executed_at' => '2026-11-05 12:10:00+00:00',
            'refund_required_reason' => 'order_cancelled',
            'refund_required_at' => '2026-11-05 12:11:00+00:00',
        ]);
        $this->payments[] = $id;

        return $id;
    }
}
