<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Staff\StaffListFilter;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/admin/staff: the phrase and the page of StaffListQuery plus the filters and the order.
 * Every parameter is taken as it comes (`mixed`) and checked here, with one Polish message per parameter that never
 * contains the submitted value.
 */
final readonly class StaffAccountListQuery
{
    public const string BAD_ROLE = 'Rola to identyfikator roli.';
    public const string BAD_STATUS = 'Status to active albo inactive.';
    public const string BAD_TOTP = 'Stan TOTP to configured, missing albo exempt.';
    public const string BAD_SORT = 'Sortowanie to lastName, -lastName, username albo -username.';
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(
        #[OA\Property(type: 'string', nullable: true, minLength: 1, maxLength: StaffListQuery::MAX_TERM_LENGTH)]
        public mixed $q = null,
        #[OA\Property(type: 'integer', minimum: 1, maximum: StaffListQuery::MAX_PAGE)]
        public mixed $page = null,
        #[OA\Property(type: 'integer', minimum: 1, maximum: StaffListQuery::MAX_PER_PAGE)]
        public mixed $perPage = null,
        #[OA\Property(type: 'string', format: 'uuid', nullable: true)]
        public mixed $roleId = null,
        #[OA\Property(type: 'string', enum: StaffListFilter::STATUSES, nullable: true)]
        public mixed $status = null,
        #[OA\Property(type: 'string', enum: StaffListFilter::TOTP_STATES, nullable: true)]
        public mixed $totp = null,
        #[OA\Property(type: 'string', enum: StaffListFilter::SORTS, nullable: true)]
        public mixed $sort = null,
    ) {
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        $this->list()->validate($context);
        if (null !== $this->roleId && (!\is_string($this->roleId) || 1 !== preg_match(self::UUID, $this->roleId))) {
            $context->buildViolation(self::BAD_ROLE)->atPath('roleId')->addViolation();
        }
        if (null !== $this->status && !\in_array($this->status, StaffListFilter::STATUSES, true)) {
            $context->buildViolation(self::BAD_STATUS)->atPath('status')->addViolation();
        }
        if (null !== $this->totp && !\in_array($this->totp, StaffListFilter::TOTP_STATES, true)) {
            $context->buildViolation(self::BAD_TOTP)->atPath('totp')->addViolation();
        }
        if (null !== $this->sort && !\in_array($this->sort, StaffListFilter::SORTS, true)) {
            $context->buildViolation(self::BAD_SORT)->atPath('sort')->addViolation();
        }
    }

    /**
     * The filter once validated.
     */
    public function filter(): StaffListFilter
    {
        /** @var string|null $roleId */
        $roleId = $this->roleId;
        /** @var string|null $status */
        $status = $this->status;
        /** @var string|null $totp */
        $totp = $this->totp;
        /** @var string|null $sort */
        $sort = $this->sort;

        return new StaffListFilter($this->list()->term(), $roleId, $status, $totp, $sort ?? StaffListFilter::SORT_LAST_NAME);
    }

    public function pageNumber(): ?int
    {
        return $this->list()->pageNumber();
    }

    public function pageSize(): ?int
    {
        return $this->list()->pageSize();
    }

    private function list(): StaffListQuery
    {
        return new StaffListQuery($this->q, $this->page, $this->perPage);
    }
}
