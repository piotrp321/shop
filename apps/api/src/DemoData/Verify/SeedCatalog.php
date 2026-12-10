<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

use App\DemoData\Identity\DemoUuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Yaml\Yaml;

/**
 * The ids of the products of fixtures/catalog.yaml (the seed catalog): the names the seed gives them
 * (`<type> <brand> <model>`) go through the slug rule of ProductSlug (AsciiSlugger 'pl', as in the expander of the file; SeedCatalogTest holds the two together), the ids are UUID v5
 * `product:<slug of the name>` of the namespace of the file. The ids of the generator (`product:<index>`) differ from
 * them; the verification tells the generated products from the seed ones by these ids.
 */
final class SeedCatalog
{
    /** @var list<string>|null */
    private ?array $ids = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%/fixtures/catalog.yaml')]
        private readonly string $file,
    ) {
    }

    /**
     * @return list<string> the id of every seed product
     */
    public function ids(): array
    {
        return $this->ids ??= $this->read();
    }

    /**
     * @return list<string>
     */
    private function read(): array
    {
        $data = Yaml::parseFile($this->file);
        if (!\is_array($data) || !\is_string($data['namespace'] ?? null) || !\is_array($data['templates'] ?? null)) {
            throw new \RuntimeException(\sprintf('The seed catalog "%s" has no namespace or templates.', $this->file));
        }
        $namespace = $data['namespace'];

        $slugger = new AsciiSlugger('pl');
        $products = [];
        foreach ($data['templates'] as $template) {
            if (!\is_array($template) || !\is_string($template['productType'] ?? null) || !\is_array($template['brands'] ?? null) || !\is_array($template['models'] ?? null)) {
                throw new \RuntimeException('A template of the seed catalog is malformed.');
            }
            foreach ($template['brands'] as $brand) {
                foreach ($template['models'] as $model) {
                    if (!\is_string($brand) || !\is_array($model) || !\is_string($model['name'] ?? null)) {
                        throw new \RuntimeException('A brand or model of the seed catalog is malformed.');
                    }
                    $slug = $slugger->slug($template['productType'].' '.$brand.' '.$model['name'])->lower()->toString();
                    $products[$slug] = DemoUuid::v5($namespace, 'product:'.$slug);
                }
            }
        }

        return array_values($products);
    }
}
