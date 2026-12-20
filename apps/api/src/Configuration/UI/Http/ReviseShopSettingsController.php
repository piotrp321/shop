<?php

declare(strict_types=1);

namespace App\Configuration\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Configuration\Application\Command\ReviseShopSettings;
use App\Shared\UI\Http\RequiredKeysBody;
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
