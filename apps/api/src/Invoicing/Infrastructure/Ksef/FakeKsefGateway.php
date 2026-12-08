<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Ksef;

use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\InvoicingSettings;
use App\Invoicing\Application\Port\KsefAnswer;
use App\Invoicing\Application\Port\KsefGateway;
use App\Invoicing\Domain\KsefNumber;
use App\Invoicing\Domain\KsefRejection;

/**
 * The local fake of KSeF (docs/features/invoicing/spec.md, D9), without any call to the Ministry of Finance and without
 * state of its own: the reference carries the moment of the sending, the NIP of the seller and the technical part of the
 * future KSeF number (`20261106100000-1234563218-0100001AF629`). A sending is processed for PROCESSING_SECONDS; then it
 * is accepted with a KSeF number of that moment, or rejected when the settings simulate rejections.
 */
final readonly class FakeKsefGateway implements KsefGateway
{
    public const int PROCESSING_SECONDS = 2;
    public const int REJECTION_CODE = 450;
    public const string REJECTION = 'Błąd weryfikacji semantyki dokumentu faktury (symulacja odrzucenia w sklepie demonstracyjnym)';
    private const string REFERENCE = '#^(\d{14})-(\d{10})-([0-9A-F]{12})$#D';

    public function __construct(private Clock $clock, private InvoicingSettings $settings)
    {
    }

    public function submit(string $sellerNip, string $xml): string
    {
        if (1 !== preg_match('#^\d{10}$#D', $sellerNip) || '' === $xml) {
            throw new \InvalidArgumentException('KSeF takes a document of a seller with a NIP.');
        }

        return \sprintf('%s-%s-%s', $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('YmdHis'), $sellerNip, strtoupper(bin2hex(random_bytes(6))));
    }

    public function status(string $reference): KsefAnswer
    {
        if (1 !== preg_match(self::REFERENCE, $reference, $parts)) {
            throw new \RuntimeException('KSeF does not know the reference.');
        }
        $sentAt = \DateTimeImmutable::createFromFormat('!YmdHis', $parts[1], new \DateTimeZone('UTC'));
        if (false === $sentAt) {
            throw new \RuntimeException('KSeF does not know the reference.');
        }
        $processedAt = $sentAt->modify(\sprintf('+%d seconds', self::PROCESSING_SECONDS));
        if ($this->clock->now() < $processedAt) {
            return KsefAnswer::processing();
        }
        if ($this->settings->simulatesKsefRejections()) {
            return KsefAnswer::rejected(KsefRejection::of(self::REJECTION_CODE, self::REJECTION));
        }

        return KsefAnswer::accepted(KsefNumber::of($parts[2], $processedAt, $parts[3]), $processedAt);
    }
}
