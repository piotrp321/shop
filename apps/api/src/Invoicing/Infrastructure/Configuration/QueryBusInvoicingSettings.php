<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Configuration;

use App\Configuration\Application\Query\GetShopSettings;
use App\Configuration\Application\Query\ShopSettingsView;
use App\Invoicing\Application\Port\InvoicingSettings;
use App\Invoicing\Application\Port\IssueSettings;
use App\Invoicing\Domain\Seller;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The seller and the switch of KSeF through Configuration's query GetShopSettings on query.bus.
 */
final class QueryBusInvoicingSettings implements InvoicingSettings
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function forIssue(): IssueSettings
    {
        /** @var ShopSettingsView $settings */
        $settings = $this->handle(new GetShopSettings());

        return new IssueSettings(
            new Seller($settings->sellerName, $settings->sellerNip, $settings->sellerStreet, $settings->sellerPostalCode, $settings->sellerCity, $settings->sellerCountry),
            $settings->ksefEnabled,
        );
    }

    public function simulatesKsefRejections(): bool
    {
        /** @var ShopSettingsView $settings */
        $settings = $this->handle(new GetShopSettings());

        return $settings->ksefSimulateRejections;
    }
}
