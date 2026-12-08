<?php

declare(strict_types=1);

namespace App\Configuration\UI\Http;

use App\Configuration\Application\Query\GetShopSettings;
use App\Configuration\Application\Query\ShopSettingsView;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The response of the settings: read after the write (or for the read itself).
 */
final class ShopSettingsResponder
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function respond(): JsonResponse
    {
        /** @var ShopSettingsView $settings */
        $settings = $this->handle(new GetShopSettings());

        return new JsonResponse(ShopSettingsResponse::of($settings));
    }
}
