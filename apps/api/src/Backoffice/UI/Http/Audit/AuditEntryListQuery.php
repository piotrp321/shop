<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Audit;

use App\Backoffice\Application\Audit\AuditEntryFilter;
use App\Backoffice\Application\Audit\ListAuditEntries;
use App\Shared\Domain\Text;
use App\Shared\Domain\WarsawDay;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the audit trail (docs/features/audit-log/spec.md, "Odczyt"). Each filter is a text checked by
 * validateFilters, so a value of another kind (`action[]=…`) is the same 400 at its field.
 */
final class AuditEntryListQuery
{
    /** The form of the type of a resource and of an action, as AuditResource and AuditChange record them. */
    public const string NAME = '/^[a-z][a-z_]{0,31}$/D';
    public const int MAX_ID_LENGTH = 255;
    /** Longer than any cursor the API hands out. */
    public const int MAX_CURSOR_LENGTH = 2048;
    public const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';
    public const string BAD_ID = 'Identyfikator ma od 1 do 255 znaków bez znaków sterujących.';
    public const string BAD_NAME = 'Podaj nazwę z małych liter łacińskich i podkreśleń, do 32 znaków.';
    public const string BAD_DAY = 'Podaj datę w formacie RRRR-MM-DD, od 2000 do 2999 roku.';
    public const string RESOURCE_ID_WITHOUT_TYPE = 'Identyfikator zasobu podaj razem z typem zasobu.';

    public function __construct(
        #[OA\Property(type: 'string', nullable: true, minLength: 1, maxLength: self::MAX_ID_LENGTH)]
        public readonly mixed $actorId = null,
        #[OA\Property(type: 'string', nullable: true, pattern: '^[a-z][a-z_]{0,31}$')]
        public readonly mixed $resourceType = null,
        #[OA\Property(type: 'string', nullable: true, minLength: 1, maxLength: self::MAX_ID_LENGTH)]
        public readonly mixed $resourceId = null,
        #[OA\Property(type: 'string', nullable: true, pattern: '^[a-z][a-z_]{0,31}$')]
        public readonly mixed $action = null,
        // `YYYY-MM-DD`, a day of Europe/Warsaw, both included.
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public readonly mixed $from = null,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public readonly mixed $to = null,
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH)]
        public readonly ?string $after = null,
    ) {
    }

    // Set after the constructor, as ListProductsQuery::$perPage: a value that is no int ("1.5") is a type error at the
    // field, not a raw string handed to an int constructor parameter.
    #[Assert\Range(min: 1, max: ListAuditEntries::MAX_PER_PAGE)]
    public int $perPage = ListAuditEntries::DEFAULT_PER_PAGE;

    #[Assert\Callback]
    public function validateFilters(ExecutionContextInterface $context): void
    {
        foreach (['actorId' => $this->actorId, 'resourceId' => $this->resourceId] as $path => $value) {
            if (null !== $value && !self::isId($value)) {
                $context->buildViolation(self::BAD_ID)->atPath($path)->addViolation();
            }
        }
        foreach (['resourceType' => $this->resourceType, 'action' => $this->action] as $path => $value) {
            if (null !== $value && !(\is_string($value) && 1 === preg_match(self::NAME, $value))) {
                $context->buildViolation(self::BAD_NAME)->atPath($path)->addViolation();
            }
        }
        if (null !== $this->resourceId && null === $this->resourceType) {
            $context->buildViolation(self::RESOURCE_ID_WITHOUT_TYPE)->atPath('resourceId')->addViolation();
        }
        $valid = true;
        foreach (['from' => $this->from, 'to' => $this->to] as $path => $day) {
            if (null !== $day && !(\is_string($day) && null !== WarsawDay::start($day))) {
                $context->buildViolation(self::BAD_DAY)->atPath($path)->addViolation();
                $valid = false;
            }
        }
        if ($valid && \is_string($this->from) && \is_string($this->to) && WarsawDay::start($this->from) > WarsawDay::start($this->to)) {
            $context->buildViolation('Data „Do” nie może być wcześniejsza niż data „Od”.')->atPath('to')->addViolation();
        }
    }

    /**
     * The filter of the valid query.
     */
    public function filter(): AuditEntryFilter
    {
        $from = \is_string($this->from) ? WarsawDay::start($this->from) : null;
        $to = \is_string($this->to) ? WarsawDay::start($this->to) : null;

        return new AuditEntryFilter(
            \is_string($this->actorId) ? $this->actorId : null,
            \is_string($this->resourceType) ? $this->resourceType : null,
            \is_string($this->resourceId) ? $this->resourceId : null,
            \is_string($this->action) ? $this->action : null,
            $from,
            $to?->modify('+1 day'),
        );
    }

    private static function isId(mixed $value): bool
    {
        return \is_string($value) && '' !== $value && mb_strlen($value) <= self::MAX_ID_LENGTH && !Text::hasForbiddenCharacters($value);
    }
}
