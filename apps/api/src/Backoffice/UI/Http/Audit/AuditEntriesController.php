<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Audit;

use App\Backoffice\Application\Audit\AuditEntryPage;
use App\Backoffice\Application\Audit\AuditEntryView;
use App\Backoffice\Application\Audit\GetAuditEntry;
use App\Backoffice\Application\Audit\InvalidAuditEntryCursor;
use App\Backoffice\Application\Audit\ListAuditEntries;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    private const string FORBIDDEN = 'The staff member lacks the `system.audit.view` permission (problem details).';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/audit-entries', name: 'backoffice_audit_entries', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listAuditEntries',
        summary: 'Audit trail',
        description: 'The changes made in the panel and by the jobs of the shop, newest first. The filters are ANDed: '
            .'`actorId` and `resourceType` with `resourceId` are the recorded ones, so they find a deleted account or resource; '
            .'`from` and `to` are days of Europe/Warsaw (`YYYY-MM-DD`, both included). Keyset pages: `after` is the '
            .'`nextCursor` of the previous page. Requires the `system.audit.view` permission.',
        tags: ['Audit'],
        parameters: [
            new OA\Parameter(name: 'actorId', in: 'query', required: false, description: 'Only the changes of this staff member.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: AuditEntryListQuery::MAX_ID_LENGTH)),
            new OA\Parameter(name: 'resourceType', in: 'query', required: false, description: 'Only the changes of this type of resource, e.g. `promotion`.', schema: new OA\Schema(type: 'string', pattern: '^[a-z][a-z_]{0,31}$')),
            new OA\Parameter(name: 'resourceId', in: 'query', required: false, description: 'Only the changes of this resource; with `resourceType` only.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: AuditEntryListQuery::MAX_ID_LENGTH)),
            new OA\Parameter(name: 'action', in: 'query', required: false, description: 'Only the changes of this action, e.g. `deleted`.', schema: new OA\Schema(type: 'string', pattern: '^[a-z][a-z_]{0,31}$')),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'The first day, `YYYY-MM-DD` in Europe/Warsaw, included.', schema: new OA\Schema(type: 'string', format: 'date', pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'The last day, `YYYY-MM-DD` in Europe/Warsaw, included; not before `from`.', schema: new OA\Schema(type: 'string', format: 'date', pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$')),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `nextCursor` of the previous page.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: AuditEntryListQuery::MAX_CURSOR_LENGTH)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: ListAuditEntries::MAX_PER_PAGE, default: ListAuditEntries::DEFAULT_PER_PAGE)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the list. Possibly an empty one.', content: new OA\JsonContent(ref: new Model(type: AuditEntryListResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getAuditEntry',
        summary: 'An entry of the audit trail',
        description: 'The entry with the values before and after, the address, the route and the correlation id. Requires the `system.audit.view` permission.',
        tags: ['Audit'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Entry id.', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The entry.', content: new OA\JsonContent(ref: new Model(type: AuditEntryResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(404, 'No such entry (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::SYSTEM_AUDIT_VIEW)]
    public function show(string $id): JsonResponse
    {
        $entry = $this->handle(new GetAuditEntry(strtolower($id)));
        \assert($entry instanceof AuditEntryView);

        return new JsonResponse(AuditEntryResponse::of($entry));
    }
}
