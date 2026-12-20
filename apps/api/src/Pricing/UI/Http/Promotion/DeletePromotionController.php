<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Command\DeletePromotion;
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
