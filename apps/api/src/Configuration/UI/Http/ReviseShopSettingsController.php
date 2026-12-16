<?php

declare(strict_types=1);

namespace App\Configuration\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Configuration\Application\Command\ReviseShopSettings;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Changes the business settings of the shop. The checks run in this order: the token (401), the permission (403), the body
 * (400, 415, 422), then the version (409).
 */
final readonly class ReviseShopSettingsController
{
    public const string LOG_MESSAGE = 'shop_settings_revised';

    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private ShopSettingsResponder $responder,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/api/v1/admin/shop-settings', name: 'configuration_revise_shop_settings', methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'reviseShopSettings',
        summary: 'Change the business settings of the shop',
        description: 'Sends every setting as it should be, based on the `version` seen. Requires the `system.shop_settings.manage` permission. The next '
            .'invoice copies the seller as saved, without a deployment; documents already issued keep their copy.',
        tags: ['Configuration'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ReviseShopSettingsRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The settings as saved.', content: new OA\JsonContent(ref: new Model(type: ShopSettingsResponse::class))),
            new ProblemResponse(400, 'The body is not valid JSON, also a text that is not valid UTF-8 (problem details).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `system.shop_settings.manage` permission (problem details).'),
            new ProblemResponse(409, 'The settings changed since the given version (problem details). Nothing is changed.'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type (problem details with `violations`, each at its field, with a Polish `title`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::SYSTEM_SHOP_SETTINGS_MANAGE)]
    public function __invoke(#[RequiredKeysBody] ReviseShopSettingsRequest $settings, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        // Validated by the payload mapping.
        \assert(\is_string($settings->sellerName) && \is_string($settings->sellerNip) && \is_string($settings->sellerStreet) && \is_string($settings->sellerPostalCode) && \is_string($settings->sellerCity));
        \assert(\is_bool($settings->ksefEnabled) && \is_bool($settings->ksefSimulateRejections) && \is_int($settings->version));
        $envelope = $this->commandBus->dispatch(new ReviseShopSettings(
            $settings->version,
            $settings->sellerName,
            $settings->sellerNip,
            $settings->sellerStreet,
            $settings->sellerPostalCode,
            $settings->sellerCity,
            $settings->ksefEnabled,
            $settings->ksefSimulateRejections,
        ));

        // After the transaction of the command has committed: who and which fields, never the values (the NIP and the
        // address are data of the seller). A revision that changes nothing is not logged.
        $changed = $envelope->last(HandledStamp::class)?->getResult();
        if (\is_array($changed) && [] !== $changed) {
            $this->logger->info(self::LOG_MESSAGE, ['actor' => $actor->id(), 'fields' => $changed, 'version' => $settings->version + 1]);
        }

        return $this->responder->respond();
    }
}
