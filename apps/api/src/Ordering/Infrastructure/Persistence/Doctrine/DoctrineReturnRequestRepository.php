<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestId;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestModifiedConcurrently;
use App\Ordering\Domain\ReturnRequestNotFound;
use App\Ordering\Domain\ReturnRequestReason;
use App\Ordering\Domain\ReturnRequestRepository;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\OrderRecord;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\OrderReturnRecord;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\ReturnRequestRecord;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\Query;

/**
 * The requests as ReturnRequestRecord rows. Only the decision changes a stored row, checked against the version it
 * was read at (#[ORM\Version]).
 */
final readonly class DoctrineReturnRequestRepository implements ReturnRequestRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(ReturnRequest $request): void
    {
        $order = $this->entityManager->find(OrderRecord::class, $request->orderId()->toString()) ?? throw new OrderNotFound();
        $record = new ReturnRequestRecord(
            $request->id()->toString(),
            $order,
            $request->sequence(),
            $request->kind()->value,
            $request->reason()?->value,
            array_map(static fn (string $variantId, int $quantity): array => ['variantId' => $variantId, 'quantity' => $quantity], array_keys($request->quantities()), array_values($request->quantities())),
            $request->submittedAt(),
            $request->idempotencyKey()->toString(),
            $request->fingerprint(),
        );
        $record->description = $request->description();
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    public function save(ReturnRequest $request): void
    {
        $record = $this->entityManager->find(ReturnRequestRecord::class, $request->id()->toString()) ?? throw new ReturnRequestNotFound();
        if ($record->version !== $request->version()) {
            throw new ReturnRequestModifiedConcurrently();
        }
        $record->status = $request->status()->value;
        $record->decidedAt = $request->decidedAt();
        $record->decidedByStaffId = $request->decidedBy()?->staffId();
        $record->decidedByUsername = $request->decidedBy()?->username();
        $record->rejectionReason = $request->rejectionReason();
        $returnId = $request->returnId();
        $record->return = null === $returnId ? null : ($this->entityManager->find(OrderReturnRecord::class, $returnId->toString()) ?? throw new \LogicException('The return of an accepted request is stored first.'));

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            throw new ReturnRequestModifiedConcurrently();
        }
    }

    public function get(ReturnRequestId $id): ReturnRequest
    {
        $record = $this->entityManager->createQueryBuilder()
            ->select('r')->from(ReturnRequestRecord::class, 'r')
            ->where('r.id = :id')->setParameter('id', $id->toString())
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getOneOrNullResult();

        return $record instanceof ReturnRequestRecord ? self::toDomain($record) : throw new ReturnRequestNotFound();
    }

    public function lock(ReturnRequestId $id): ReturnRequest
    {
        $managed = $this->entityManager->getUnitOfWork()->tryGetById($id->toString(), ReturnRequestRecord::class);
        if (!$managed instanceof ReturnRequestRecord) {
            $record = $this->entityManager->find(ReturnRequestRecord::class, $id->toString(), LockMode::PESSIMISTIC_WRITE);

            return null === $record ? throw new ReturnRequestNotFound() : self::toDomain($record);
        }
        $this->entityManager->refresh($managed, LockMode::PESSIMISTIC_WRITE);

        return self::toDomain($managed);
    }

    public function ofOrder(OrderId $orderId): array
    {
        /** @var list<ReturnRequestRecord> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('r')->from(ReturnRequestRecord::class, 'r')
            ->where('IDENTITY(r.order) = :orderId')->setParameter('orderId', $orderId->toString())
            ->orderBy('r.sequence', 'ASC')
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return array_map(self::toDomain(...), $records);
    }

    private static function toDomain(ReturnRequestRecord $record): ReturnRequest
    {
        $quantities = [];
        foreach ($record->lines as $line) {
            $quantities[$line['variantId']] = $line['quantity'];
        }
        $decidedBy = null === $record->decidedByStaffId || null === $record->decidedByUsername ? null : StaffActor::of($record->decidedByStaffId, $record->decidedByUsername);

        return ReturnRequest::reconstitute(
            ReturnRequestId::fromString($record->id),
            OrderId::fromString($record->order->id),
            $record->sequence,
            ReturnRequestKind::from($record->kind),
            null === $record->reason ? null : ReturnRequestReason::from($record->reason),
            $record->description,
            $quantities,
            ReturnRequestStatus::from($record->status),
            $record->submittedAt,
            $record->decidedAt,
            $decidedBy,
            $record->rejectionReason,
            null === $record->return ? null : OrderReturnId::fromString($record->return->id),
            IdempotencyKey::fromString($record->idempotencyKey),
            $record->requestFingerprint,
            $record->version,
        );
    }
}
