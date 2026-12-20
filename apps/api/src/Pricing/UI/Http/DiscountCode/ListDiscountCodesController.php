<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\DiscountCode;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Query\DiscountCodeList;
use App\Pricing\Application\Query\InvalidDiscountCodeCursor;
use App\Pricing\Application\Query\ListDiscountCodes;
use App\Pricing\Domain\DiscountCode\DiscountCodeStatus;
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

final class ListDiscountCodesController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/discount-codes', name: 'pricing_discount_codes', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::MARKETING_DISCOUNT_CODES_MANAGE)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] DiscountCodeListQuery $query = new DiscountCodeListQuery()): JsonResponse
    {
        $status = $query->statusFilter();

        try {
            /** @var DiscountCodeList $list */
            $list = $this->handle(new ListDiscountCodes(null === $status ? null : DiscountCodeStatus::from($status), $query->codePrefix(), $query->cursor(), $query->pageSize()));
        } catch (InvalidDiscountCodeCursor) {
            // A cursor nobody issued is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(DiscountCodeListQuery::CURSOR_MESSAGE, null, [], $query, 'after', null)]));
        }

        return new JsonResponse(DiscountCodeListResponse::of($list));
    }
}
