<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use App\Backoffice\Application\Export\InvalidExportListCursor;
use App\Backoffice\Application\Import\ApproveImport;
use App\Backoffice\Application\Import\CancelImport;
use App\Backoffice\Application\Import\CompleteImport;
use App\Backoffice\Application\Import\CreateImport;
use App\Backoffice\Application\Import\DeleteImport;
use App\Backoffice\Application\Import\GetImport;
use App\Backoffice\Application\Import\ImportDetails;
use App\Backoffice\Application\Import\ImportJob;
use App\Backoffice\Application\Import\ImportList;
use App\Backoffice\Application\Import\ImportNotFound;
use App\Backoffice\Application\Import\ImportStatus;
use App\Backoffice\Application\Import\ImportTypes;
use App\Backoffice\Application\Import\IssueImportPartUrls;
use App\Backoffice\Application\Import\IssueImportReportDownload;
use App\Backoffice\Application\Import\ListImports;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\UI\Http\Export\ExportListQuery;
use App\Backoffice\UI\Http\Export\TransferAccess;
use App\Backoffice\UI\Http\Export\TransferTypeVoter;
use App\Shared\Domain\Text;
use App\Shared\Infrastructure\Http\ClientIp;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The CSV imports of the panel (docs/features/csv-transfer/spec.md, I1–I4, I13–I15, U3): a staff member starts a job,
 * sends its file in parts straight to the storage, completes the upload, follows the validation, approves the job,
 * downloads the report of errors, cancels or deletes it. Every endpoint checks the import permission of the job's type
 * at the moment of the request and the ownership (the author, or any job with `system.transfers.view_all`); a job the staff member may not see
 * is a 404. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class ImportsController
{
    use HandleTrait;

    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
    private const string UNKNOWN_TYPE = 'Nie ma takiego rodzaju importu.';

    public function __construct(
        #[Autowire(service: 'command.bus')] MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private readonly MessageBusInterface $queryBus,
        private readonly TransferAccess $access,
        private readonly ImportTypes $types,
        private readonly ClientIp $clientIp,
        #[Autowire(param: 'app.imports.part_bytes')] private readonly int $partBytes,
    ) {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/imports', name: 'backoffice_create_import', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'createImport',
        summary: 'Start a CSV import',
        description: 'Starts an import job, pending its file, and the upload of the file to the storage: the browser sends the parts to the addresses of '
            .'`POST /imports/{id}/parts` and completes the upload with `POST /imports/{id}/complete`. A staff member has at most 2 jobs pending, '
            .'validating or running; the file has a limit of size. Needs the import permission of the type.',
        tags: ['Transfers'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CreateImportRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The job, pending its file.', content: new OA\JsonContent(ref: new Model(type: CreateImportResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member may not import this type (problem details).'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A key is missing or invalid, an unknown type (Polish `violations` at `type`, `fileName` or `size`), or a file over the limit (problem details).'),
            new ProblemResponse(429, 'The staff member has 2 imports pending, validating or running already (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted('ROLE_STAFF')]
    #[IsGranted(TransferTypeVoter::IMPORT, subject: 'httpRequest')]
    public function create(
        #[RequiredKeysBody]
        CreateImportRequest $request,
        Request $httpRequest,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
    ): JsonResponse {
        // Validated by the body mapping.
        \assert(\is_string($request->type) && \is_string($request->fileName) && \is_int($request->size));
        if (!\in_array($request->type, $this->access->knownImportTypes(), true)) {
            throw self::unprocessable($request, 'type', self::UNKNOWN_TYPE, $request->type);
        }
        if (!$this->access->mayImport($request->type)) {
            throw new AccessDeniedHttpException();
        }

        $id = Uuid::v7()->toRfc4122();
        $this->handle(new CreateImport($id, $request->type, Text::normalize($request->fileName), $request->size, $staffMember->id(), $staffMember->username(), $this->clientIp->address($httpRequest)));

        return new JsonResponse(
            new CreateImportResponse(ImportResponse::of($this->job($id), true), $this->partBytes, $this->partCount($request->size)),
            Response::HTTP_CREATED,
        );
    }

    #[Route('/api/v1/admin/imports/{id}/parts', name: 'backoffice_import_parts', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'issueImportPartUrls',
        summary: 'Addresses of parts of the file of a CSV import',
        description: 'Signed PUT addresses of the parts, valid for 60 seconds, each bound to the SHA-256 of the part\'s content, so the storage refuses '
            .'another content. Ask again for a part whose address expired. Only for a job pending its file; its author or a staff member with `system.transfers.manage_all`.',
        tags: ['Transfers'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ImportPartsRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The addresses.', content: new OA\JsonContent(ref: new Model(type: ImportPartUrlsResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'A job of another staff member, without `system.transfers.manage_all` (problem details).'),
            new ProblemResponse(404, 'No such job, or one the staff member may not see (problem details).'),
            new ProblemResponse(409, 'The file of the job was sent already, or the job ended (problem details).'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The list of parts is missing or invalid, or a number is past the parts of the file (Polish `violations` at `parts`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted('ROLE_STAFF')]
    public function parts(string $id, #[RequiredKeysBody] ImportPartsRequest $request, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $beyond = $request->beyond($this->partCount($this->managed($id, $staffMember)->job->size));
        if (null !== $beyond) {
            throw self::unprocessable($request, $beyond[0], $beyond[1], null);
        }
        $urls = $this->handle(new IssueImportPartUrls($id, $request->parts()));
        \assert(\is_array($urls));

        /** @var array<int, string> $urls */
        return new JsonResponse(ImportPartUrlsResponse::of($urls));
    }

    #[Route('/api/v1/admin/imports/{id}/complete', name: 'backoffice_complete_import', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'completeImport',
        summary: 'Complete the upload of the file of a CSV import',
        description: 'Completes the upload from the parts sent, compares the size of the file with the declared one and reads its header: a file '
            .'refused for its size, encoding or header is removed, its job fails with the reason, and the answer is a 422 at `file`. An accepted file '
            .'starts the validation. Its author or a staff member with `system.transfers.manage_all`.',
        tags: ['Transfers'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CompleteImportRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The job, validating.', content: new OA\JsonContent(ref: new Model(type: ImportResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'A job of another staff member, without `system.transfers.manage_all` (problem details).'),
            new ProblemResponse(404, 'No such job, or one the staff member may not see (problem details).'),
            new ProblemResponse(409, 'The file of the job was sent already, or the job ended (problem details).'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The list of parts is invalid (`violations` at `parts`), a part did not arrive (problem details; send the file again), or the file is refused (a Polish `violations` entry at `file`; the job failed).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted('ROLE_STAFF')]
    public function complete(string $id, #[RequiredKeysBody] CompleteImportRequest $request, Request $httpRequest, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $this->managed($id, $staffMember);
        $refused = $this->handle(new CompleteImport($id, $request->parts(), $staffMember->id(), $staffMember->username(), $this->clientIp->address($httpRequest)));
        if (\is_string($refused)) {
            throw self::unprocessable($request, 'file', $refused, null);
        }

        return new JsonResponse(ImportResponse::of($this->job($id), true));
    }

    #[Route('/api/v1/admin/imports', name: 'backoffice_imports', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listImports',
        summary: 'CSV import jobs',
        description: 'A page of the import jobs, the newest first: the staff member\'s own, and with `system.transfers.view_all` every staff member\'s, '
            .'only of the types the staff member may import now. Page with the opaque `nextCursor` as `after`.',
        tags: ['Transfers'],
        parameters: [
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `nextCursor` of the previous page.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: ExportListQuery::MAX_CURSOR_LENGTH)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: ExportListQuery::MAX_PER_PAGE, default: ExportListQuery::DEFAULT_PER_PAGE)),
            new OA\Parameter(name: 'author', in: 'query', required: false, description: 'With `system.transfers.view_all`, `mine` lists only their own jobs; `all` (the default) everyone\'s. Other staff members see only their own either way.', schema: new OA\Schema(type: 'string', enum: [ExportListQuery::MINE, ExportListQuery::ALL], default: ExportListQuery::ALL)),
            new OA\Parameter(name: 'type', in: 'query', required: false, description: 'Only the jobs of this type (the `type` of a job); a type the staff member may not list gives an empty list.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', required: false, description: 'Only the jobs in this status.', schema: new OA\Schema(type: 'string', enum: ['pending', 'validating', 'awaiting_approval', 'running', 'completed', 'completed_with_errors', 'failed', 'cancelled'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the list. Possibly an empty one.', content: new OA\JsonContent(ref: new Model(type: ImportListResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted('ROLE_STAFF')]
    public function list(
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ExportListQuery $query = new ExportListQuery(),
    ): JsonResponse {
        try {
            $list = $this->ask(new ListImports(
                $this->access->seesAllAuthors() && !$query->onlyMine() ? null : $staffMember->id(),
                $query->types($this->access->knownImportTypes(), $this->access->importTypes()),
                $query->after,
                $query->perPage,
                $query->status(array_column(ImportStatus::cases(), 'value')),
            ));
        } catch (InvalidExportListCursor) {
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(ExportListQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }
        \assert($list instanceof ImportList);

        return new JsonResponse(ImportListResponse::of($list, fn (ImportJob $job): bool => $this->access->manages($staffMember, $job->staffId)));
    }

    #[Route('/api/v1/admin/imports/{id}', name: 'backoffice_import', requirements: ['id' => self::UUID], methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getImport',
        summary: 'A CSV import job',
        description: 'The job with the summary of its validation, and with `system.transfers.view_all` the operations on its files (the audit). Its author or a staff member with `system.transfers.view_all`, with the import permission of its type.',
        tags: ['Transfers'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The job.', content: new OA\JsonContent(ref: new Model(type: ImportDetailsResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(404, 'No such job, or one the staff member may not see (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted('ROLE_STAFF')]
    public function show(string $id, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        return new JsonResponse(ImportDetailsResponse::of($details = $this->visible($id, $staffMember), $this->access->manages($staffMember, $details->job->staffId), $this->access->seesAllAuthors()));
    }

    #[Route('/api/v1/admin/imports/{id}/approve', name: 'backoffice_approve_import', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'approveImport',
        summary: 'Approve a validated CSV import',
        description: 'Starts the execution of a job awaiting the approval: every row is checked again and applied, a row with an error goes to the report and does not stop the others. Its author or a staff member with `system.transfers.manage_all`, with the import permission of its type.',
        tags: ['Transfers'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The job, running.', content: new OA\JsonContent(ref: new Model(type: ImportResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'A job of another staff member, without `system.transfers.manage_all` (problem details).'),
            new ProblemResponse(404, 'No such job, or one the staff member may not see (problem details).'),
            new ProblemResponse(409, 'The job does not await the approval (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted('ROLE_STAFF')]
    public function approve(string $id, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $this->managed($id, $staffMember);
        $this->handle(new ApproveImport($id, $staffMember->id(), $staffMember->username()));

        return new JsonResponse(ImportResponse::of($this->job($id), true));
    }

    #[Route('/api/v1/admin/imports/{id}/cancel', name: 'backoffice_cancel_import', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'cancelImport',
        summary: 'Cancel a CSV import job',
        description: 'Cancels a job before its end: the upload is aborted, the validation or the execution stops before its next row. The rows applied stay. Its author or a staff member with `system.transfers.manage_all`.',
        tags: ['Transfers'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The job, cancelled.', content: new OA\JsonContent(ref: new Model(type: ImportResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'A job of another staff member, without `system.transfers.manage_all` (problem details).'),
            new ProblemResponse(404, 'No such job, or one the staff member may not see (problem details).'),
            new ProblemResponse(409, 'The job ended already (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted('ROLE_STAFF')]
    public function cancel(string $id, Request $request, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $this->managed($id, $staffMember);
        $this->handle(new CancelImport($id, $staffMember->id(), $staffMember->username(), $this->clientIp->address($request)));

        return new JsonResponse(ImportResponse::of($this->job($id), true));
    }

    #[Route('/api/v1/admin/imports/{id}/errors/download', name: 'backoffice_download_import_errors', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'downloadImportErrors',
        summary: 'A signed address of the report of errors of a CSV import',
        description: 'Records the download in the audit of the job and returns a GET address of the report valid for 60 seconds. Its author or a staff member with `system.transfers.view_all`, with the import permission of its type.',
        tags: ['Transfers'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The address.', content: new OA\JsonContent(ref: new Model(type: ImportReportResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(404, 'No such job, or one the staff member may not see (problem details).'),
            new ProblemResponse(409, 'The job has no report of errors (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted('ROLE_STAFF')]
    public function errors(string $id, Request $request, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $this->visible($id, $staffMember);
        $url = $this->handle(new IssueImportReportDownload($id, $staffMember->id(), $staffMember->username(), $this->clientIp->address($request)));
        \assert(\is_string($url));

        return new JsonResponse(new ImportReportResponse($url));
    }

    #[Route('/api/v1/admin/imports/{id}', name: 'backoffice_delete_import', requirements: ['id' => self::UUID], methods: ['DELETE'])]
    #[Security(name: 'backoffice')]
    #[OA\Delete(
        operationId: 'deleteImport',
        summary: 'Delete a CSV import job',
        description: 'Removes the job, its file, its report and its audit. A job pending, validating or running has to be cancelled first. Its author or a staff member with `system.transfers.manage_all`.',
        tags: ['Transfers'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 204, description: 'Removed.'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'A job of another staff member, without `system.transfers.manage_all` (problem details).'),
            new ProblemResponse(404, 'No such job, or one the staff member may not see (problem details).'),
            new ProblemResponse(409, 'The job is pending, validating or running: cancel it first (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted('ROLE_STAFF')]
    public function delete(string $id, #[CurrentUser] AuthenticatedStaffMember $staffMember): Response
    {
        $this->managed($id, $staffMember);
        $this->handle(new DeleteImport($id));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/v1/admin/imports/templates/{type}', name: 'backoffice_import_template', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getImportTemplate',
        summary: 'The template of a CSV import',
        description: 'A file with the header of the type and an example row, in the format of the imports. Needs the import permission of the type.',
        tags: ['Transfers'],
        parameters: [new OA\Parameter(name: 'type', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'prices')],
        responses: [
            new OA\Response(response: 200, description: 'The template, as an attachment.', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string'))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member may not import this type (problem details).'),
            new ProblemResponse(404, 'No such type (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted('ROLE_STAFF')]
    public function template(string $type): Response
    {
        if (!\in_array($type, $this->access->knownImportTypes(), true)) {
            throw new NotFoundHttpException(self::UNKNOWN_TYPE);
        }
        if (!$this->access->mayImport($type)) {
            throw new AccessDeniedHttpException();
        }

        return new Response($this->types->template($type), Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $this->types->templateName($type)),
        ]);
    }

    private function visible(string $id, AuthenticatedStaffMember $staffMember): ImportDetails
    {
        $details = $this->ask(new GetImport($id));
        if (!$details instanceof ImportDetails || !$this->access->seesImport($staffMember, $details->job->type, $details->job->staffId)) {
            throw new ImportNotFound();
        }

        return $details;
    }

    /**
     * A job the staff member sees and may change; one they only see is refused, not hidden.
     */
    private function managed(string $id, AuthenticatedStaffMember $staffMember): ImportDetails
    {
        $details = $this->visible($id, $staffMember);
        if (!$this->access->manages($staffMember, $details->job->staffId)) {
            throw new AccessDeniedHttpException();
        }

        return $details;
    }

    private function partCount(int $size): int
    {
        return intdiv($size + $this->partBytes - 1, $this->partBytes);
    }

    private function job(string $id): ImportJob
    {
        $details = $this->ask(new GetImport($id));
        \assert($details instanceof ImportDetails);

        return $details->job;
    }

    private function ask(object $query): mixed
    {
        return $this->queryBus->dispatch($query)->last(HandledStamp::class)?->getResult();
    }

    private static function unprocessable(object $request, string $path, string $message, mixed $value): UnprocessableEntityHttpException
    {
        return new UnprocessableEntityHttpException('', new ValidationFailedException($request, new ConstraintViolationList([new ConstraintViolation($message, null, [], $request, $path, $value)])));
    }
}
