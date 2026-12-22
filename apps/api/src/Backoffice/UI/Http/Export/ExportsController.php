<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use App\Backoffice\Application\Export\CancelExport;
use App\Backoffice\Application\Export\CreateExport;
use App\Backoffice\Application\Export\DeleteExport;
use App\Backoffice\Application\Export\ExportDetails;
use App\Backoffice\Application\Export\ExportJob;
use App\Backoffice\Application\Export\ExportList;
use App\Backoffice\Application\Export\ExportNotFound;
use App\Backoffice\Application\Export\ExportStatus;
use App\Backoffice\Application\Export\GetExport;
use App\Backoffice\Application\Export\InvalidExportFilters;
use App\Backoffice\Application\Export\InvalidExportListCursor;
use App\Backoffice\Application\Export\IssueExportDownload;
use App\Backoffice\Application\Export\ListExports;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Shared\Infrastructure\Http\ClientIp;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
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
 * The asynchronous CSV exports of the panel's grids (docs/features/csv-transfer/spec.md, E1, E9, E10, R3, U3): a staff
 * member starts a job, follows it in the tab of the transfers, downloads its file by a signed address, cancels or
 * deletes it. Every endpoint checks the permission of the job's type at the moment of the request and the ownership
 * (the author, or any job with `system.transfers.view_all`); a job the staff member may not see is a 404. Every response is `private,
 * no-store` (PrivateResponseCacheSubscriber).
 */
final class ExportsController
{
    use HandleTrait;

    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
    private const string UNKNOWN_TYPE = 'Nie ma takiego rodzaju eksportu.';

    public function __construct(
        #[Autowire(service: 'command.bus')] MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private readonly MessageBusInterface $queryBus,
        private readonly TransferAccess $access,
        private readonly ClientIp $clientIp,
    ) {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/exports', name: 'backoffice_create_export', methods: ['POST'])]
    #[IsGranted('ROLE_STAFF')]
    #[IsGranted(TransferTypeVoter::EXPORT, subject: 'httpRequest')]
    public function create(
        #[RequiredKeysBody]
        CreateExportRequest $request,
        Request $httpRequest,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
    ): JsonResponse {
        // Validated by the body mapping.
        \assert(\is_string($request->type) && \is_array($request->filters));
        /** @var array<array-key, mixed> $filters */
        $filters = $request->filters;
        if (!\in_array($request->type, $this->access->knownTypes(), true)) {
            throw self::unprocessable($request, 'type', self::UNKNOWN_TYPE, $request->type);
        }
        if (!$this->access->mayExport($request->type)) {
            throw new AccessDeniedHttpException();
        }

        $id = Uuid::v7()->toRfc4122();
        try {
            $this->handle(new CreateExport($id, $request->type, $filters, $staffMember->id(), $staffMember->username()));
        } catch (InvalidExportFilters $invalid) {
            throw new UnprocessableEntityHttpException('', new ValidationFailedException($request, $invalid->violations));
        }

        return new JsonResponse(ExportResponse::of($this->job($id), true), Response::HTTP_ACCEPTED);
    }

    #[Route('/api/v1/admin/exports', name: 'backoffice_exports', methods: ['GET'])]
    #[IsGranted('ROLE_STAFF')]
    public function list(
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ExportListQuery $query = new ExportListQuery(),
    ): JsonResponse {
        try {
            $list = $this->ask(new ListExports(
                $this->access->seesAllAuthors() && !$query->onlyMine() ? null : $staffMember->id(),
                $query->types($this->access->knownTypes(), $this->access->exportTypes()),
                $query->after,
                $query->perPage,
                $query->status(array_column(ExportStatus::cases(), 'value')),
            ));
        } catch (InvalidExportListCursor) {
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(ExportListQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }
        \assert($list instanceof ExportList);

        return new JsonResponse(ExportListResponse::of($list, fn (ExportJob $job): bool => $this->access->manages($staffMember, $job->staffId)));
    }

    #[Route('/api/v1/admin/exports/{id}', name: 'backoffice_export', requirements: ['id' => self::UUID], methods: ['GET'])]
    #[IsGranted('ROLE_STAFF')]
    public function show(string $id, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        // The audit of the downloads needs system.transfers.view_all (S5).
        return new JsonResponse(ExportDetailsResponse::of($details = $this->visible($id, $staffMember), $this->access->manages($staffMember, $details->job->staffId), $this->access->seesAllAuthors()));
    }

    #[Route('/api/v1/admin/exports/{id}/cancel', name: 'backoffice_cancel_export', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[IsGranted('ROLE_STAFF')]
    public function cancel(string $id, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $this->managed($id, $staffMember);
        $this->handle(new CancelExport($id));

        return new JsonResponse(ExportResponse::of($this->job($id), true));
    }

    #[Route('/api/v1/admin/exports/{id}/download', name: 'backoffice_download_export', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[IsGranted('ROLE_STAFF')]
    public function download(string $id, Request $request, #[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        $this->visible($id, $staffMember);
        $url = $this->handle(new IssueExportDownload($id, $staffMember->id(), $staffMember->username(), $this->clientIp->address($request)));
        \assert(\is_string($url));

        return new JsonResponse(new ExportDownloadResponse($url));
    }

    #[Route('/api/v1/admin/exports/{id}', name: 'backoffice_delete_export', requirements: ['id' => self::UUID], methods: ['DELETE'])]
    #[IsGranted('ROLE_STAFF')]
    public function delete(string $id, #[CurrentUser] AuthenticatedStaffMember $staffMember): Response
    {
        $this->managed($id, $staffMember);
        $this->handle(new DeleteExport($id));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function visible(string $id, AuthenticatedStaffMember $staffMember): ExportDetails
    {
        $details = $this->ask(new GetExport($id));
        if (!$details instanceof ExportDetails || !$this->access->sees($staffMember, $details->job->type, $details->job->staffId)) {
            throw new ExportNotFound();
        }

        return $details;
    }

    /**
     * A job the staff member sees and may change; one they only see is refused, not hidden.
     */
    private function managed(string $id, AuthenticatedStaffMember $staffMember): ExportDetails
    {
        $details = $this->visible($id, $staffMember);
        if (!$this->access->manages($staffMember, $details->job->staffId)) {
            throw new AccessDeniedHttpException();
        }

        return $details;
    }

    private function job(string $id): ExportJob
    {
        $details = $this->ask(new GetExport($id));
        \assert($details instanceof ExportDetails);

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
