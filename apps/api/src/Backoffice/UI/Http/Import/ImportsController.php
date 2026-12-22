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
use App\Shared\UI\Http\RequiredKeysBody;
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
    #[IsGranted('ROLE_STAFF')]
    public function show(string $id, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        return new JsonResponse(ImportDetailsResponse::of($details = $this->visible($id, $staffMember), $this->access->manages($staffMember, $details->job->staffId), $this->access->seesAllAuthors()));
    }

    #[Route('/api/v1/admin/imports/{id}/approve', name: 'backoffice_approve_import', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[IsGranted('ROLE_STAFF')]
    public function approve(string $id, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $this->managed($id, $staffMember);
        $this->handle(new ApproveImport($id, $staffMember->id(), $staffMember->username()));

        return new JsonResponse(ImportResponse::of($this->job($id), true));
    }

    #[Route('/api/v1/admin/imports/{id}/cancel', name: 'backoffice_cancel_import', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[IsGranted('ROLE_STAFF')]
    public function cancel(string $id, Request $request, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $this->managed($id, $staffMember);
        $this->handle(new CancelImport($id, $staffMember->id(), $staffMember->username(), $this->clientIp->address($request)));

        return new JsonResponse(ImportResponse::of($this->job($id), true));
    }

    #[Route('/api/v1/admin/imports/{id}/errors/download', name: 'backoffice_download_import_errors', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[IsGranted('ROLE_STAFF')]
    public function errors(string $id, Request $request, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $this->visible($id, $staffMember);
        $url = $this->handle(new IssueImportReportDownload($id, $staffMember->id(), $staffMember->username(), $this->clientIp->address($request)));
        \assert(\is_string($url));

        return new JsonResponse(new ImportReportResponse($url));
    }

    #[Route('/api/v1/admin/imports/{id}', name: 'backoffice_delete_import', requirements: ['id' => self::UUID], methods: ['DELETE'])]
    #[IsGranted('ROLE_STAFF')]
    public function delete(string $id, #[CurrentUser] AuthenticatedStaffMember $staffMember): Response
    {
        $this->managed($id, $staffMember);
        $this->handle(new DeleteImport($id));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/v1/admin/imports/templates/{type}', name: 'backoffice_import_template', methods: ['GET'])]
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
