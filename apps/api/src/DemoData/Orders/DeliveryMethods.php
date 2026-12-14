<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

use App\DemoData\Identity\DemoUuid;
use App\DemoData\Random\Prng;
use Symfony\Component\Yaml\Yaml;

/**
 * The three methods of apps/api/fixtures/delivery-methods.yaml (the file `delivery:seed-demo` reads) in the order of the
 * file, with the share of the generated orders each takes: the first (the standard courier) 70%, the second (the
 * express courier) 20%, the third (the pickup point) 10%. The file keeps exactly these three.
 *
 * The id of a method is the id the shop has for the name (the panel filters the orders by it), else a UUID v5 of the seed
 * and the position in the file: the generator reads no table, its loader hands the ids over.
 */
final readonly class DeliveryMethods
{
    private const array WEIGHTS = [70, 20, 10];

    /**
     * @param non-empty-list<DeliveryMethod> $methods
     */
    private function __construct(private array $methods)
    {
    }

    /**
     * @param array<string, string> $ids the ids of the methods of the shop by the lower-case name
     *
     * @throws \InvalidArgumentException a file that is not the three methods
     */
    public static function fromFile(string $path, string $namespace, array $ids = []): self
    {
        $entries = is_file($path) ? Yaml::parseFile($path) : null;
        if (!\is_array($entries) || !array_is_list($entries) || \count($entries) !== \count(self::WEIGHTS)) {
            throw new \InvalidArgumentException(\sprintf('The file %s must hold the %d demo delivery methods the orders of the generator take.', $path, \count(self::WEIGHTS)));
        }
        $methods = [];
        foreach ($entries as $position => $entry) {
            if (!\is_array($entry) || !\is_string($entry['name'] ?? null) || !\is_int($entry['priceGross'] ?? null)) {
                throw new \InvalidArgumentException(\sprintf('The demo delivery method %d of %s has no name or price.', $position + 1, $path));
            }
            $template = $entry['trackingUrlTemplate'] ?? null;
            $free = $entry['freeFromGross'] ?? null;
            $methods[] = new DeliveryMethod(
                $ids[mb_strtolower($entry['name'])] ?? DemoUuid::v5($namespace, 'delivery-method:'.$position),
                $entry['name'],
                \is_string($template) ? $template : null,
                $entry['priceGross'],
                \is_int($free) ? $free : null,
                'pickup_point' === ($entry['kind'] ?? 'courier'),
                self::WEIGHTS[$position],
            );
        }

        return new self($methods);
    }

    public function draw(Prng $prng): DeliveryMethod
    {
        return $this->methods[$prng->weighted(array_map(static fn (DeliveryMethod $method): int => $method->weight, $this->methods))];
    }

    /**
     * @return non-empty-list<DeliveryMethod>
     */
    public function all(): array
    {
        return $this->methods;
    }
}
