<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Port\OrderPersonalData;
use App\Ordering\Domain\Contact;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Anonymizes a batch of real orders in one statement (an explicit exception from the persistence through records,
 * apps/api/CLAUDE.md, like the purge of carts): the candidates come from the partial index ordering_order_retention_idx
 * (the real orders that still have personal data), oldest first, locked FOR UPDATE SKIP LOCKED, so an order a staff
 * command holds waits for the next run instead of blocking it. Each order gets ANONYMIZED in every personal field, loses its billing details,
 * ANONYMIZED_FINGERPRINT as the fingerprint of its request and its version raised, so a command that read it before
 * (OrderRecord with #[ORM\Version]) ends in a version conflict instead of writing the data back. The condition repeats
 * the predicate of the index as a literal (Contact::ANONYMIZED is the empty text): the planner uses a partial index only
 * when it can prove the query implies its predicate.
 *
 * The customer of the panel holds a copy of the contact of its newest order (DbalCustomerSummaries): its copy goes
 * with that order only. The condition on last_order_id is checked again on the newest version of the row, so a newer
 * order placed meanwhile keeps its contact; a copy written later from an anonymized order is anonymized already.
 *
 * The corrections of the details of the order by staff (ordering_order_details_change) keep the names of the changed
 * fields, the moment and the staff member; their values before and after become null (docs/features/order-edit/spec.md,
 * E7).
 *
 * The description of a return or complaint request (free text of the customer) goes 30 days after its submission, in
 * batches of its own: a request may come long after the order is anonymized (docs/features/post-sale/spec.md).
 */
final readonly class DbalOrderPersonalData implements OrderPersonalData
{
    /**
     * The fingerprint of the request of an anonymized order: the real one is a SHA-256 of the contact and the address
     * (RequestFingerprint), which would let anyone who knows them confirm the order. A repeat of the placement with
     * its key gets the conflict of a key with other content, without the order.
     */
    public const string ANONYMIZED_FINGERPRINT = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(private Connection $connection)
    {
    }

    public function anonymizePlacedBefore(\DateTimeImmutable $placedBefore, int $limit): int
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('A batch has at least one order.');
        }
        $anonymized = $this->connection->fetchOne(
            <<<'SQL'
                WITH batch AS (
                    SELECT id FROM ordering_order
                    WHERE NOT demo AND email <> '' AND placed_at < CAST(:placedBefore AS timestamptz)
                    ORDER BY placed_at, id
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                ), orders AS (
                    UPDATE ordering_order o
                    SET email = :anonymized, full_name = :anonymized, phone = :anonymized, street = CASE WHEN street IS NULL THEN NULL ELSE :anonymized END,
                        postal_code = CASE WHEN postal_code IS NULL THEN NULL ELSE :anonymized END, city = CASE WHEN city IS NULL THEN NULL ELSE :anonymized END, billing_details = NULL, request_fingerprint = :fingerprint, version = o.version + 1
                    FROM batch WHERE o.id = batch.id
                    RETURNING o.id, o.customer_id
                ), customers AS (
                    UPDATE ordering_customer c
                    SET email = :anonymized, full_name = :anonymized, phone = :anonymized
                    FROM orders WHERE c.customer_id = orders.customer_id AND c.last_order_id = orders.id
                    RETURNING c.customer_id
                ), details AS (
                    UPDATE ordering_order_details_change d
                    SET changes = (
                        SELECT jsonb_agg(jsonb_build_object('field', change->>'field', 'before', NULL, 'after', NULL) ORDER BY n)
                        FROM jsonb_array_elements(d.changes) WITH ORDINALITY AS x(change, n)
                    )
                    FROM orders WHERE d.order_id = orders.id
                    RETURNING d.order_id
                )
                SELECT count(*) FROM orders
                SQL,
            [
                'anonymized' => Contact::ANONYMIZED,
                'fingerprint' => self::ANONYMIZED_FINGERPRINT,
                'placedBefore' => $placedBefore->format('Y-m-d H:i:s.uP'),
                'limit' => $limit,
            ],
            ['limit' => ParameterType::INTEGER],
        );

        \assert(\is_int($anonymized));

        return $anonymized;
    }

    public function clearRequestDescriptionsSubmittedBefore(\DateTimeImmutable $submittedBefore, int $limit): int
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('A batch has at least one request.');
        }
        // The condition repeats the predicate of ordering_return_request_retention_idx, as above.
        $cleared = $this->connection->fetchOne(
            <<<'SQL'
                WITH batch AS (
                    SELECT id FROM ordering_return_request
                    WHERE NOT demo AND description IS NOT NULL AND submitted_at < CAST(:submittedBefore AS timestamptz)
                    ORDER BY submitted_at, id
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                ), requests AS (
                    UPDATE ordering_return_request r
                    SET description = NULL, request_fingerprint = :fingerprint, version = r.version + 1
                    FROM batch WHERE r.id = batch.id
                    RETURNING r.id
                )
                SELECT count(*) FROM requests
                SQL,
            [
                'fingerprint' => self::ANONYMIZED_FINGERPRINT,
                'submittedBefore' => $submittedBefore->format('Y-m-d H:i:s.uP'),
                'limit' => $limit,
            ],
            ['limit' => ParameterType::INTEGER],
        );

        \assert(\is_int($cleared));

        return $cleared;
    }
}
