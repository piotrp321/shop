<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Audit;

use App\Backoffice\Application\Audit\AuditEntryPage;
use App\Backoffice\Application\Audit\AuditEntryView;
use App\Backoffice\Application\Audit\GetAuditEntry;
use App\Backoffice\Application\Audit\InvalidAuditEntryCursor;
use App\Backoffice\Application\Audit\ListAuditEntries;
use App\Backoffice\Application\Security\PermissionCatalog;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The audit trail of the panel, read only (docs/features/audit-log/spec.md, "Odczyt"), with `system.audit.view`.
 */
final class AuditEntriesController
{
    use HandleTrait;

    /** A UUID in any letter case; anything else matches no route (404), like an unknown entry. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/audit-entries', name: 'backoffice_audit_entries', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::SYSTEM_AUDIT_VIEW)]
    public function list(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] AuditEntryListQuery $query = new AuditEntryListQuery()): JsonResponse
    {
        try {
            $page = $this->handle(new ListAuditEntries($query->filter(), $query->after, $query->perPage));
        } catch (InvalidAuditEntryCursor) {
            // A cursor nobody issued is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(AuditEntryListQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }
        \assert($page instanceof AuditEntryPage);

        return new JsonResponse(AuditEntryListResponse::of($page));
    }

    #[Route('/api/v1/admin/audit-entries/{id}', name: 'backoffice_audit_entry', requirements: ['id' => self::UUID], methods: ['GET'])]
    #[IsGranted(PermissionCatalog::SYSTEM_AUDIT_VIEW)]
    public function show(string $id): JsonResponse
    {
        $entry = $this->handle(new GetAuditEntry(strtolower($id)));
        \assert($entry instanceof AuditEntryView);

        return new JsonResponse(AuditEntryResponse::of($entry));
    }
}
