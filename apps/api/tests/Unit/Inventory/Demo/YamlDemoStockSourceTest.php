<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Demo;

use App\Inventory\Application\Demo\DemoWarehouse;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Infrastructure\Demo\YamlDemoStockSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class YamlDemoStockSourceTest extends TestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        if (null !== $this->file && is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testLoadsPatternsInFileOrder(): void
    {
        $list = new YamlDemoStockSource($this->write(<<<'YAML'
            # comment
            stock:
              "przewodnik-*-tatry-zachodnie-*": 0
              "przewodnik-*": 35
            YAML))->load();

        self::assertSame(0, $list->quantityFor('przewodnik-norvane-atlas-tatry-zachodnie-oprawa-miekka'));
        self::assertSame(35, $list->quantityFor('przewodnik-norvane-atlas-bieszczady-oprawa-miekka'));
        self::assertSame([], $list->warehouses());
    }

    public function testLoadsTheWarehousesAndTheStockSplitAmongThem(): void
    {
        $list = new YamlDemoStockSource($this->write(<<<'YAML'
            warehouses:
              - {id: 0193a000-0000-7000-8000-000000000002, code: KRAKOW, name: Magazyn Kraków, priority: 2}
            stock:
              "plecak-*": {GLOWNY: 30, KRAKOW: 18}
              "przewodnik-*": 35
            YAML))->load();

        self::assertEquals([new DemoWarehouse('0193a000-0000-7000-8000-000000000002', 'KRAKOW', 'Magazyn Kraków', 2)], $list->warehouses());
        self::assertSame([Warehouse::MAIN_ID => 30, '0193a000-0000-7000-8000-000000000002' => 18], $list->unitsFor('plecak-a'));
        self::assertSame([Warehouse::MAIN_ID => 35], $list->unitsFor('przewodnik-a'));
    }

    #[DataProvider('invalidFiles')]
    public function testInvalidFileIsRejected(string $contents, string $message): void
    {
        $source = new YamlDemoStockSource($this->write($contents));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $source->load();
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidFiles(): iterable
    {
        yield 'not YAML' => ["stock:\n  \"przewodnik-*\": [35\n", 'not valid YAML'];
        yield 'empty' => ['', 'mapping'];
        yield 'a list' => ["- 35\n", 'mapping'];
        yield 'patterns without the section stock' => ["\"przewodnik-*\": 35\n", 'stock'];
        yield 'an unknown section' => ["stock:\n  \"przewodnik-*\": 35\nmagazyny: []\n", 'magazyny'];
        yield 'the stock as a list' => ["stock:\n  - 35\n", 'mapping'];
        yield 'quantity as a fraction' => ["stock:\n  \"przewodnik-*\": 3.5\n", 'integer'];
        yield 'quantity as text' => ["stock:\n  \"przewodnik-*\": \"35\"\n", 'integer'];
        yield 'units of a warehouse as text' => ["stock:\n  \"przewodnik-*\": {GLOWNY: \"3\"}\n", 'integer'];
        yield 'duplicate pattern' => ["stock:\n  \"przewodnik-*\": 35\n  \"przewodnik-*\": 40\n", 'not valid YAML'];
        yield 'invalid pattern' => ["stock:\n  \"*\": 35\n", 'letter or digit'];
        yield 'negative quantity' => ["stock:\n  \"przewodnik-*\": -1\n", 'przewodnik-*'];
        yield 'the warehouses not a list' => ["warehouses: {KRAKOW: 2}\nstock:\n  \"przewodnik-*\": 35\n", 'warehouses'];
        yield 'a warehouse without its priority' => ["warehouses:\n  - {id: 0193a000-0000-7000-8000-000000000002, code: KRAKOW, name: Kraków}\nstock:\n  \"przewodnik-*\": 35\n", 'warehouses'];
        yield 'a warehouse with an unknown field' => ["warehouses:\n  - {id: 0193a000-0000-7000-8000-000000000002, code: KRAKOW, name: Kraków, priority: 2, city: Kraków}\nstock:\n  \"przewodnik-*\": 35\n", 'warehouses'];
    }

    public function testMissingFileIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist');

        new YamlDemoStockSource('/nonexistent/stock.yaml')->load();
    }

    private function write(string $contents): string
    {
        $this->file = tempnam(sys_get_temp_dir(), 'stock');
        file_put_contents($this->file, $contents);

        return $this->file;
    }
}
