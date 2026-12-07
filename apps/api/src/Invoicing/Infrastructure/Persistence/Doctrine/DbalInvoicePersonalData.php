<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Persistence\Doctrine;

use App\Invoicing\Application\Port\InvoicePersonalData;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Anonymizes a batch of documents in one statement (an explicit exception from the persistence through records, like
 * DbalOrderPersonalData): the candidates come from the partial index invoicing_invoice_retention_idx, oldest first,
 * locked FOR UPDATE SKIP LOCKED. A command on an order reads its documents FOR UPDATE under the lock of the order
 * (DoctrineInvoiceRepository::ofOrder), so the batch skips them until it ends, and a command that comes after the batch
 * reads the removed buyer and its raised version. The condition repeats the predicate of the index as a literal, so
 * the planner can use it.
 */
final readonly class DbalInvoicePersonalData implements InvoicePersonalData
{
    private const string REMOVED_BUYER = '{"type":"removed","name":"","nip":null,"street":"","postalCode":"","city":"","country":""}';

    public function __construct(private Connection $connection)
    {
    }

    public function anonymizePlacedBefore(\DateTimeImmutable $placedBefore, int $limit): int
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('A batch has at least one document.');
        }
        $anonymized = $this->connection->fetchOne(
            <<<'SQL'
                WITH batch AS (
                    SELECT id FROM invoicing_invoice
                    WHERE (NOT demo) AND (NOT personal_data_removed) AND order_placed_at < CAST(:placedBefore AS timestamptz)
                    ORDER BY order_placed_at, id
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                ), documents AS (
                    UPDATE invoicing_invoice i
                    SET buyer = CAST(:removed AS jsonb), buyer_nip = NULL, buyer_email = NULL, personal_data_removed = true, version = i.version + 1
                    FROM batch WHERE i.id = batch.id
                    RETURNING i.id
                )
                SELECT count(*) FROM documents
                SQL,
            [
                'removed' => self::REMOVED_BUYER,
                'placedBefore' => $placedBefore->format('Y-m-d H:i:s.uP'),
                'limit' => $limit,
            ],
            ['limit' => ParameterType::INTEGER],
        );
        \assert(\is_int($anonymized));

        return $anonymized;
    }
}
