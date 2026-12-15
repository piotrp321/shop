<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

use App\DemoData\Identity\DemoUuid;
use App\DemoData\Random\Prng;
use Symfony\Component\Yaml\Yaml;

/**
 * The methods of apps/api/fixtures/delivery-methods.yaml (the file `delivery:seed-demo` reads) in the order of the file,
 * each with the share of the generated orders it takes (`orderShare`, relative; 0 for none, and an inactive method takes
 * none, as the shop would not offer it).
 *
 * The id of a method is the id the shop has for the name (the panel filters the orders by it), else a UUID v5 of the seed
 * and the position in the file: the generator reads no table, its loader hands the ids over.
 */
final readonly class DeliveryMethods
{
    /**
     * @param non-empty-list<DeliveryMethod> $methods
     */
    private function __construct(private array $methods)
    {
    }

    /**
     * @param array<string, string> $ids the ids of the methods of the shop by the lower-case name
     *
     * @throws \InvalidArgumentException a file that is not a list of methods with their shares, a share of an inactive
     *                                   method or no share at all
     */
    public static function fromFile(string $path, string $namespace, array $ids = []): self
    {
        $entries = is_file($path) ? Yaml::parseFile($path) : null;
        if (!\is_array($entries) || [] === $entries || !array_is_list($entries)) {
            throw new \InvalidArgumentException(\sprintf('The file %s must hold the demo delivery methods the orders of the generator take.', $path));
        }
        $methods = [];
        foreach ($entries as $position => $entry) {
            if (!\is_array($entry) || !\is_string($entry['name'] ?? null) || !\is_int($entry['priceGross'] ?? null)) {
                throw new \InvalidArgumentException(\sprintf('The demo delivery method %d of %s has no name or price.', $position + 1, $path));
            }
            $share = $entry['orderShare'] ?? null;
            if (!\is_int($share) || $share < 0 || ($share > 0 && false === ($entry['active'] ?? true))) {
                throw new \InvalidArgumentException(\sprintf('The demo delivery method "%s" of %s needs an orderShare of 0 or more, 0 when it is inactive.', $entry['name'], $path));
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
                $share,
            );
        }
        if (0 === array_sum(array_map(static fn (DeliveryMethod $method): int => $method->weight, $methods))) {
            throw new \InvalidArgumentException(\sprintf('No demo delivery method of %s takes a share of the orders.', $path));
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
