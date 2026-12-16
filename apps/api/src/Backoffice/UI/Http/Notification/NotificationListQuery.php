<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Notification;

use OpenApi\Attributes as OA;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/admin/notifications, taken as it comes (`mixed`) and checked here, so a value of the
 * wrong kind gets the same Polish message as a bad value.
 */
final readonly class NotificationListQuery
{
    public const int MAX_LIMIT = 50;
    public const int DEFAULT_LIMIT = 10;
    public const string BAD_BEFORE = 'Kursor to identyfikator UUID ostatniego powiadomienia poprzedniej strony.';
    public const string BAD_LIMIT = 'Liczba powiadomień to liczba całkowita od 1 do 50.';

    public function __construct(
        #[OA\Property(description: 'The id of the last notification of the previous page; the next page follows it.', type: 'string', format: 'uuid', nullable: true)]
        public mixed $before = null,
        #[OA\Property(type: 'integer', minimum: 1, maximum: self::MAX_LIMIT, default: self::DEFAULT_LIMIT)]
        public mixed $limit = null,
    ) {
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if (null !== $this->before && null === $this->cursor()) {
            $context->buildViolation(self::BAD_BEFORE)->atPath('before')->addViolation();
        }
        if (null !== $this->limit && null === $this->size()) {
            $context->buildViolation(self::BAD_LIMIT)->atPath('limit')->addViolation();
        }
    }

    public function cursor(): ?string
    {
        return \is_string($this->before) && Uuid::isValid($this->before) ? strtolower($this->before) : null;
    }

    public function size(): ?int
    {
        if (null === $this->limit) {
            return self::DEFAULT_LIMIT;
        }
        $limit = \is_string($this->limit) && 1 === preg_match('/^[1-9][0-9]{0,1}$/D', $this->limit) ? (int) $this->limit : null;

        return null !== $limit && $limit <= self::MAX_LIMIT ? $limit : null;
    }
}
