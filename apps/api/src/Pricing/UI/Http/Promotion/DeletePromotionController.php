<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Command\DeletePromotion;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final readonly class DeletePromotionController
{
    /** A positive integer that fits a bigint. */
    private const string VERSION = '/^[1-9][0-9]{0,17}$/D';

    public function __construct(#[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus)
    {
    }

    #[Route('/api/v1/admin/promotions/{id}', name: 'pricing_delete_promotion', methods: ['DELETE'])]
    #[Security(name: 'backoffice')]
    #[OA\Delete(
        operationId: 'deletePromotion',
        summary: 'Delete a planned promotion',
        description: 'Deletes a promotion that has not started, based on the `version` seen. Requires the `marketing.promotions.manage` permission. '
            .'An active or ended promotion is kept for ever (409 `promotion-not-editable`); end an active one with a change of its end.',
        tags: ['Pricing'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Promotion id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'version', in: 'query', required: true, description: 'The `version` of the promotion the deletion is based on.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Deleted.'),
            new ProblemResponse(400, 'The version is missing or not a positive integer (problem details with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `marketing.promotions.manage` permission (problem details).'),
            new ProblemResponse(404, 'No such promotion, also an id that is not a UUID (problem details).'),
            new ProblemResponse(409, 'The promotion changed since the given version (`about:blank`) or is not planned (`promotion-not-editable`); see `PricingConflictProblem`. Nothing is changed.', 'PricingConflictProblem'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::MARKETING_PROMOTIONS_MANAGE)]
    public function __invoke(string $id, Request $request): Response
    {
        // `all()`, not `get()`: a bracketed key (`version[]=1`) must be a violation, not an exception.
        $version = $request->query->all()['version'] ?? null;
        if (!\is_string($version) || 1 !== preg_match(self::VERSION, $version)) {
            throw new ValidationFailedException($request, new ConstraintViolationList([new ConstraintViolation('Wersja musi być dodatnią liczbą całkowitą.', null, [], $request, 'version', null)]));
        }

        $this->commandBus->dispatch(new DeletePromotion($id, (int) $version));

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
