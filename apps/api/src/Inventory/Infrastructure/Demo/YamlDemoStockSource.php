<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Demo;

use App\Inventory\Application\Demo\DemoStockList;
use App\Inventory\Application\Demo\DemoWarehouse;
use App\Inventory\Application\Port\DemoStockSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The demo stock from apps/api/fixtures/stock.yaml: the warehouses besides the main one (section `warehouses`) and a
 * mapping of variant key pattern to the units on the shelf (section `stock`): a number for the main warehouse or a
 * mapping of warehouse codes to numbers.
 */
final readonly class YamlDemoStockSource implements DemoStockSource
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/fixtures/stock.yaml')]
        private string $path,
    ) {
    }

    public function load(): DemoStockList
    {
        if (!is_file($this->path) || !is_readable($this->path)) {
            throw new \InvalidArgumentException(\sprintf('The demo stock file "%s" does not exist or is not readable.', $this->path));
        }

        try {
            $definition = Yaml::parseFile($this->path);
        } catch (ParseException $e) {
            throw new \InvalidArgumentException(\sprintf('The demo stock file is not valid YAML: %s', $e->getMessage()), 0, $e);
        }

        if (!\is_array($definition) || [] === $definition || array_is_list($definition)) {
            throw new \InvalidArgumentException('The demo stock file must be a mapping with the sections "stock" and, optionally, "warehouses".');
        }
        $unknown = array_diff(array_map(strval(...), array_keys($definition)), ['warehouses', 'stock']);
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('The demo stock file has the unknown section "%s"; it may only have "stock" and "warehouses".', implode('", "', $unknown)));
        }
        $stock = $definition['stock'] ?? throw new \InvalidArgumentException('The demo stock file must have the section "stock".');
        if (!\is_array($stock) || [] === $stock || array_is_list($stock)) {
            throw new \InvalidArgumentException('The section "stock" must be a mapping of variant key patterns to numbers of units.');
        }

        $rules = [];
        foreach ($stock as $pattern => $quantity) {
            if (!\is_string($pattern)) {
                throw new \InvalidArgumentException('The section "stock" must be a mapping of variant key patterns to numbers of units.');
            }
            if (!\is_int($quantity) && !self::isUnitsByCode($quantity)) {
                throw new \InvalidArgumentException(\sprintf('The demo stock of "%s" must be an integer number of units or a mapping of warehouse codes to integer numbers of units.', $pattern));
            }
            $rules[] = ['pattern' => $pattern, 'quantity' => $quantity];
        }

        return new DemoStockList($rules, self::warehouses($definition['warehouses'] ?? []));
    }

    /**
     * @phpstan-assert-if-true array<string, int> $quantity
     */
    private static function isUnitsByCode(mixed $quantity): bool
    {
        if (!\is_array($quantity) || ([] !== $quantity && array_is_list($quantity))) {
            return false;
        }
        foreach ($quantity as $code => $units) {
            if (!\is_string($code) || !\is_int($units)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<DemoWarehouse>
     */
    private static function warehouses(mixed $warehouses): array
    {
        $invalid = new \InvalidArgumentException('The section "warehouses" must be a list of warehouses, each with an id, a code, a name, a priority and optionally a street, postalCode, city, contactPerson, email and phone.');
        if (!\is_array($warehouses) || !array_is_list($warehouses)) {
            throw $invalid;
        }

        return array_map(static function (mixed $warehouse) use ($invalid): DemoWarehouse {
            $optional = ['street', 'postalCode', 'city', 'contactPerson', 'email', 'phone'];
            if (!\is_array($warehouse) || [] !== array_diff(array_keys($warehouse), ['id', 'code', 'name', 'priority', ...$optional])
                || !\is_string($warehouse['id'] ?? null) || !\is_string($warehouse['code'] ?? null)
                || !\is_string($warehouse['name'] ?? null) || !\is_int($warehouse['priority'] ?? null)) {
                throw $invalid;
            }
            $text = static function (string $key) use ($warehouse, $invalid): ?string {
                $value = $warehouse[$key] ?? null;

                return null === $value || \is_string($value) ? $value : throw $invalid;
            };

            return new DemoWarehouse(
                $warehouse['id'], $warehouse['code'], $warehouse['name'], $warehouse['priority'],
                $text('street'), $text('postalCode'), $text('city'), $text('contactPerson'), $text('email'), $text('phone'),
            );
        }, $warehouses);
    }
}
