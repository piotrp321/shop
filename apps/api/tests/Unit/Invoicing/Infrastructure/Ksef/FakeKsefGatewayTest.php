<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Infrastructure\Ksef;

use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\InvoicingSettings;
use App\Invoicing\Application\Port\IssueSettings;
use App\Invoicing\Domain\KsefNumber;
use App\Invoicing\Infrastructure\Ksef\FakeKsefGateway;
use App\Invoicing\Infrastructure\Messaging\MessengerKsefQueue;
use PHPUnit\Framework\TestCase;

/**
 * F18 (docs/features/invoicing/spec.md): the fake processes a sending, then accepts it with a valid KSeF number or
 * rejects it with a code when the settings simulate rejections.
 */
final class FakeKsefGatewayTest extends TestCase
{
    private \DateTimeImmutable $now;
    private bool $rejections = false;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-11-06 22:59:59+00:00');
    }

    public function testASendingIsProcessedThenAcceptedWithAKsefNumberOfTheSeller(): void
    {
        $gateway = $this->gateway();
        $reference = $gateway->submit('1234563218', '<Faktura/>');

        self::assertMatchesRegularExpression('#^20261106225959-1234563218-[0-9A-F]{12}$#D', $reference);
        self::assertTrue($gateway->status($reference)->isProcessing());

        $this->now = $this->now->modify('+1 second');
        self::assertTrue($gateway->status($reference)->isProcessing());

        $this->now = $this->now->modify('+1 second');
        $answer = $gateway->status($reference);

        self::assertNotNull($answer->number);
        self::assertSame(35, \strlen($answer->number->toString()));
        self::assertTrue(KsefNumber::isValid($answer->number->toString()));
        self::assertSame('1234563218-20261107-'.substr($reference, -12), substr($answer->number->toString(), 0, 32), 'The day of the acceptance in Warsaw.');
        self::assertEquals(new \DateTimeImmutable('2026-11-06 23:00:01+00:00'), $answer->acceptedAt);
        self::assertEquals($answer, $gateway->status($reference), 'The answer does not change.');
    }

    public function testTheSettingsSimulateARejectionWithACode(): void
    {
        $this->rejections = true;
        $gateway = $this->gateway();
        $reference = $gateway->submit('1234563218', '<Faktura/>');
        $this->now = $this->now->modify('+2 seconds');

        $answer = $gateway->status($reference);

        self::assertNull($answer->number);
        self::assertSame(FakeKsefGateway::REJECTION_CODE, $answer->rejection?->code);
        self::assertFalse($answer->isProcessing());
    }

    public function testTheFirstCheckOfTheQueueFindsTheSendingProcessed(): void
    {
        $gateway = $this->gateway();
        $reference = $gateway->submit('1234563218', '<Faktura/>');
        $this->now = $this->now->modify(\sprintf('+%d milliseconds', MessengerKsefQueue::CHECK_DELAY_MS));

        self::assertFalse($gateway->status($reference)->isProcessing());
    }

    public function testEachSendingHasItsOwnReference(): void
    {
        $gateway = $this->gateway();

        self::assertNotSame($gateway->submit('1234563218', '<Faktura/>'), $gateway->submit('1234563218', '<Faktura/>'));
    }

    public function testAnUnknownReferenceIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->gateway()->status('nieznany');
    }

    private function gateway(): FakeKsefGateway
    {
        $clock = new class($this) implements Clock {
            public function __construct(private readonly FakeKsefGatewayTest $test)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return $this->test->now();
            }
        };
        $settings = new class($this) implements InvoicingSettings {
            public function __construct(private readonly FakeKsefGatewayTest $test)
            {
            }

            public function forIssue(): IssueSettings
            {
                throw new \LogicException('Not used.');
            }

            public function simulatesKsefRejections(): bool
            {
                return $this->test->rejections();
            }
        };

        return new FakeKsefGateway($clock, $settings);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function rejections(): bool
    {
        return $this->rejections;
    }
}
