<?php

declare(strict_types=1);

namespace App\Tests\Integration\Delivery\Export;

use App\Delivery\Domain\DeliveryMethod;
use App\Delivery\Domain\DeliveryMethodDescription;
use App\Delivery\Domain\DeliveryMethodId;
use App\Delivery\Domain\DeliveryMethodName;
use App\Delivery\Domain\DeliveryPosition;
use App\Delivery\Domain\DeliveryPrice;
use App\Delivery\Domain\FreeDeliveryThreshold;
use App\Delivery\Infrastructure\Persistence\Doctrine\DoctrineDeliveryMethodRepository;
use App\Delivery\UI\Http\Export\DeliveryMethodExportQuery;
use App\Delivery\UI\Http\Export\DeliveryMethodExportSource;
use App\Shared\Infrastructure\Export\ExportPage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The export of the delivery methods (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E4) on shop_test (rolled back
 * after each test): every method by id, only those created at or before the start of the job.
 */
final class DeliveryMethodExportSourceTest extends KernelTestCase
{
    private const string STARTED_AT = '2026-12-07T12:00:00+00:00';

    private EntityManagerInterface $entityManager;
    private DoctrineDeliveryMethodRepository $methods;
    private DeliveryMethodExportSource $source;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $this->methods = new DoctrineDeliveryMethodRepository($entityManager);
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->source = new DeliveryMethodExportSource($bus);
        $entityManager->getConnection()->executeStatement('DELETE FROM delivery_method');
    }

    public function testEveryMethodIsARowWithItsAmountsPositionAndPanelStatus(): void
    {
        $courier = $this->save('Kurier "ekspres"', 1999, 29_900, true, 10);
        $pickup = $this->save('=Odbiór osobisty', 0, null, false, 0);

        self::assertSame(
            [
                ['Kurier "ekspres"', '19,99', '299,00', 10, 'Aktywna', $courier],
                ['=Odbiór osobisty', '0,00', null, 0, 'Nieaktywna', $pickup],
            ],
            $this->export(10),
        );
        self::assertSame(['nazwa', 'cena', 'darmowa_od', 'kolejnosc', 'status', 'id_metody'], $this->source->header());
        self::assertSame(['delivery_methods', 'metody-dostawy', 'EXPORT_DELIVERY_METHODS'], [$this->source->type(), $this->source->fileName(), $this->source->attribute()]);
    }

    public function testThePagesReadEachMethodOnceByIdWithoutTheMethodsCreatedAfterTheStart(): void
    {
        $ids = [];
        foreach (range(1, 5) as $number) {
            $ids[] = $this->save('Kurier '.$number, 1000 + $number, null, true, $number);
        }
        $this->save('Kurier późniejszy', 999, null, true, 9, new \DateTimeImmutable(self::STARTED_AT)->modify('+1 second'));
        $ids[] = $this->save('Kurier w chwili startu', 999, null, true, 9, new \DateTimeImmutable(self::STARTED_AT));

        $first = $this->source->page(new DeliveryMethodExportQuery(), null, new \DateTimeImmutable(self::STARTED_AT), 2);
        self::assertFalse($first->ended);
        // A method of an earlier page revised now is not read again: its id is the key.
        $this->entityManager->getConnection()->executeStatement('UPDATE delivery_method SET position = 99, version = version + 1 WHERE id = ?', [$ids[0]]);
        $rows = $this->rest($first, 2);

        self::assertSame($ids, array_column($rows, 5));
        self::assertSame(1, $rows[0][3], 'the first method as read on the first page');
    }

    public function testAPageAfterTheEndKeepsItsCursorAndThereAreNoFilters(): void
    {
        $only = $this->save('Kurier', 1999, null, true, 10);

        $page = $this->source->page(new DeliveryMethodExportQuery(), null, new \DateTimeImmutable(self::STARTED_AT), 1);
        self::assertSame(['after' => $only], $page->cursor);
        self::assertTrue($page->ended);
        $empty = $this->source->page(new DeliveryMethodExportQuery(), $page->cursor, new \DateTimeImmutable(self::STARTED_AT), 1);
        self::assertSame([[], ['after' => $only], true], [$empty->rows, $empty->cursor, $empty->ended]);
        self::assertSame([], $this->source->describe(new DeliveryMethodExportQuery()));
    }

    /**
     * @return list<list<string|int|null>>
     */
    private function export(int $limit): array
    {
        return $this->rest($this->source->page(new DeliveryMethodExportQuery(), null, new \DateTimeImmutable(self::STARTED_AT), max(1, $limit)), max(1, $limit));
    }

    /**
     * The rows of the first page and of the pages after it.
     *
     * @param positive-int $limit
     *
     * @return list<list<string|int|null>>
     */
    private function rest(ExportPage $first, int $limit): array
    {
        $rows = $first->rows;
        $page = $first;
        $pages = 1;
        while (!$page->ended && $pages++ < 20) {
            $page = $this->source->page(new DeliveryMethodExportQuery(), $page->cursor, new \DateTimeImmutable(self::STARTED_AT), $limit);
            $rows = [...$rows, ...$page->rows];
        }

        return $rows;
    }

    private function save(string $name, int $price, ?int $freeFrom, bool $active, int $position, ?\DateTimeImmutable $createdAt = null): string
    {
        $createdAt ??= new \DateTimeImmutable('2026-11-20T10:00:00+00:00');
        $id = Uuid::v7()->toRfc4122();
        $this->methods->save(DeliveryMethod::reconstitute(
            DeliveryMethodId::fromString($id),
            DeliveryMethodName::stored($name),
            DeliveryMethodDescription::of(null),
            DeliveryPrice::of($price),
            FreeDeliveryThreshold::optional($freeFrom),
            $active,
            DeliveryPosition::of($position),
            null,
            $createdAt,
            $createdAt,
            1,
        ));

        return $id;
    }
}
