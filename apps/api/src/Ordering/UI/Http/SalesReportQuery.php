<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReportRange;
use App\Shared\Domain\WarsawDay;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/admin/reports/sales and the filters of the export `sales_report`: the first and the last
 * day of the report (Europe/Warsaw, both included). Both are taken as they come (`mixed`) and checked here, so a value
 * of the wrong kind (`from[]=…`) gets the same Polish message. The messages never contain the submitted value.
 */
final readonly class SalesReportQuery
{
    public const string MISSING_DAY = 'Podaj datę.';
    public const string BAD_DAY = 'Podaj datę w formacie RRRR-MM-DD, od 2000 do 2999 roku.';
    public const string INVERTED = 'Data „Do” nie może być wcześniejsza niż data „Od”.';
    public const string TOO_LONG = 'Zakres raportu może mieć najwyżej 3660 dni.';

    public function __construct(
        #[OA\Property(type: 'string', format: 'date')]
        public mixed $from = null,
        #[OA\Property(type: 'string', format: 'date')]
        public mixed $to = null,
    ) {
    }

    /**
     * Both days are required dates, the first not after the last, at most SalesReportRange::MAX_DAYS days.
     */
    #[Assert\Callback]
    public function validateRange(ExecutionContextInterface $context): void
    {
        $valid = true;
        foreach (['from' => $this->from, 'to' => $this->to] as $path => $day) {
            if (null === $day || '' === $day) {
                $context->buildViolation(self::MISSING_DAY)->atPath($path)->addViolation();
                $valid = false;
            } elseif (!\is_string($day) || null === WarsawDay::start($day)) {
                $context->buildViolation(self::BAD_DAY)->atPath($path)->addViolation();
                $valid = false;
            }
        }
        if (!$valid || !\is_string($this->from) || !\is_string($this->to)) {
            return;
        }
        if (WarsawDay::start($this->from) > WarsawDay::start($this->to)) {
            $context->buildViolation(self::INVERTED)->atPath('to')->addViolation();

            return;
        }
        try {
            SalesReportRange::ofDays($this->from, $this->to);
        } catch (\InvalidArgumentException) {
            $context->buildViolation(self::TOO_LONG)->atPath('to')->addViolation();
        }
    }

    /**
     * The first day, once valid.
     */
    public function from(): string
    {
        \assert(\is_string($this->from));

        return $this->from;
    }

    /**
     * The last day, once valid.
     */
    public function to(): string
    {
        \assert(\is_string($this->to));

        return $this->to;
    }
}
