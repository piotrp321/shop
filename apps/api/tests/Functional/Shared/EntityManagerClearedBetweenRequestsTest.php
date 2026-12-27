<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Configuration\Infrastructure\Persistence\Doctrine\Record\ShopSettingsRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The worker mode of FrankenPHP (docs/features/api-runtime/spec.md, R7, P17): the entity manager is cleared before the
 * next request of the same kernel, whatever the request before used. The services resetter resets only the services that
 * exist, and the entity manager is cleared by the registry (`doctrine`), which a request can go without. A request that
 * ends at the router has none of the services that happen to create the registry (the validator, the resolver of the
 * entities), so only CloseConnectionBetweenRequests creates it here. Without debug: the profiling of the debug mode
 * creates the registry in every request and would hide the difference.
 */
final class EntityManagerClearedBetweenRequestsTest extends WebTestCase
{
    public function testAnEntityOfOneRequestIsNotKeptForTheNextRequestOfTheKernel(): void
    {
        $client = self::createClient(['debug' => false]);
        $client->disableReboot();
        $client->request('GET', '/no-such-route');
        self::assertResponseStatusCodeSame(404);

        $entityManager = $client->getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        // A managed entity without a query: the test needs only the identity map.
        $settings = $entityManager->getReference(ShopSettingsRecord::class, ShopSettingsRecord::ID);
        self::assertNotNull($settings);
        self::assertTrue($entityManager->contains($settings));

        $client->request('GET', '/no-such-route');

        self::assertResponseStatusCodeSame(404);
        self::assertFalse($entityManager->contains($settings), 'the next request must not get the entity from the memory of the previous one');
    }
}
