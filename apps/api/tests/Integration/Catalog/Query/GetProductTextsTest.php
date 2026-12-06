<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Query;

use App\Catalog\Application\Query\GetProductTexts;
use App\Catalog\Application\Query\ProductTexts;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Zenstruck\Foundry\Test\Factories;

/**
 * GetProductTexts on PostgreSQL (shop_test, rolled back after each test).
 */
final class GetProductTextsTest extends KernelTestCase
{
    use Factories;

    public function testItGivesTheTextsByIdAndLeavesOutUnknownIdsAndNonIds(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager)->save($category);
        $product = ProductFactory::createOne(['mainCategory' => $category, 'brand' => 'Rzeka', 'shortDescription' => 'Lekki', 'description' => 'Opis']);
        new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable());
        $id = $product->id()->toString();

        $texts = $this->texts([$id, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5bff', 'not-an-id']);

        self::assertEquals([$id => new ProductTexts('Rzeka', 'Lekki', 'Opis')], $texts);
        self::assertSame([], $this->texts([]));
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, ProductTexts>
     */
    private function texts(array $ids): array
    {
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $stamp = $bus->dispatch(new GetProductTexts($ids))->last(HandledStamp::class);
        self::assertNotNull($stamp);
        $result = $stamp->getResult();
        self::assertIsArray($result);

        /** @var array<string, ProductTexts> $result */
        return $result;
    }
}
