<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Demo;

use App\Catalog\Application\Address\ProductSlug;
use App\Catalog\Application\Address\VariantKey;
use App\Catalog\Application\Demo\DemoCatalog;
use App\Catalog\Application\Demo\DemoCategory;
use App\Catalog\Application\Demo\DemoProduct;
use App\Catalog\Domain\Product\ProductParameter;
use App\Catalog\Domain\Product\VariantValues;
use Symfony\Component\Uid\Uuid;

/**
 * Expands the definition deterministically (no randomness) into categories and products.
 *
 * Products get a global 0-based expansion index: templates in file order, then brands and models. A product
 * is imageless when (index + 1) % imagelessEvery == 0; the others take pool[index % count(pool)] of their template.
 * A product (brand + model) with images of its own in the template's "productImages" takes all of them in file order
 * instead, also where the imageless rule would apply; the index of every product is counted the same either way.
 * The variants of a product are the product of the values of its axes in file order (the first axis varies slowest);
 * a product without axes has one default variant. Ids are UUID v5 in the definition's namespace: 'category:<slug path>',
 * 'product:<product key>' and 'variant:<variant key>' (<product key>/standard for the default variant). The product key
 * is the slug of the name (ProductSlug, the one the API computes; nothing stores it); the variant key is the one of
 * Catalog's VariantKey, so a repeated product key is rejected like a repeated variant key. The brand of a product is the brand of its name;
 * its SKUs and EANs come from DemoVariantCodes, and a repeated SKU is rejected like a repeated key.
 */
final readonly class DemoCatalogExpander
{
    /**
     * The photo paths are $imagesDir/<file>; whether the files exist is not checked here.
     *
     * @throws \InvalidArgumentException on a duplicated category path, product key (slug of the name) or variant key, or an unknown category path
     */
    public function expand(DemoCatalogDefinition $definition, string $imagesDir): DemoCatalog
    {
        $namespace = Uuid::fromString($definition->namespace);

        $categories = [];
        $idsByPath = [];
        foreach ($definition->categories as $root) {
            $this->addCategory($namespace, $root, null, '', $categories, $idsByPath);
        }

        $products = [];
        $slugs = [];
        $variantKeys = [];
        $skus = [];
        $index = 0;
        foreach ($definition->templates as $template) {
            $main = $this->categoryId($idsByPath, $template->category);
            $additional = array_map(fn (string $path): string => $this->categoryId($idsByPath, $path), $template->additionalCategories);

            foreach ($template->brands as $brand) {
                foreach ($template->models as $model) {
                    $name = \sprintf('%s %s %s', $template->productType, $brand, $model['name']);
                    $slug = ProductSlug::of($name);
                    if (isset($slugs[$slug])) {
                        throw new \InvalidArgumentException(\sprintf('The product key "%s" is produced more than once.', $slug));
                    }
                    $slugs[$slug] = true;

                    $variants = [];
                    foreach ($this->combinations($template->axisValues) as $values) {
                        $variantKey = $this->variantKey($name, $values);
                        if (isset($variantKeys[$variantKey])) {
                            throw new \InvalidArgumentException(\sprintf('The variant key "%s" is produced more than once.', $variantKey));
                        }
                        $variantKeys[$variantKey] = true;
                        $sku = DemoVariantCodes::sku($brand, $model['name'], $values);
                        if (isset($skus[$sku])) {
                            throw new \InvalidArgumentException(\sprintf('The SKU "%s" of the product "%s" is produced more than once.', $sku, $slug));
                        }
                        $skus[$sku] = true;
                        $variants[] = [
                            'id' => Uuid::v5($namespace, 'variant:'.$variantKey)->toRfc4122(),
                            'values' => $values,
                            'sku' => $sku,
                            'ean' => DemoVariantCodes::ean($variantKey),
                        ];
                    }

                    $products[] = new DemoProduct(
                        Uuid::v5($namespace, 'product:'.$slug)->toRfc4122(),
                        $name,
                        $model['description'],
                        $brand,
                        $this->description($template, $model),
                        $this->parameters($template, $model),
                        $main,
                        $additional,
                        $template->taxClass,
                        $this->images($template, $brand, $model['name'], $index, $definition->imagelessEvery),
                        $template->variantAxes,
                        $variants,
                    );
                    ++$index;
                }
            }
        }

        $photoPaths = [];
        foreach ($products as $product) {
            foreach ($product->images as $image) {
                $photoPaths[$image['file']] ??= rtrim($imagesDir, '/').'/'.$image['file'];
            }
        }

        return new DemoCatalog($categories, $products, $photoPaths);
    }

    /**
     * @param list<DemoCategory>    $categories
     * @param array<string, string> $idsByPath
     */
    private function addCategory(Uuid $namespace, DemoCategoryNode $node, ?string $parentId, string $parentPath, array &$categories, array &$idsByPath): void
    {
        $path = '' === $parentPath ? $node->slug : $parentPath.'/'.$node->slug;
        if (isset($idsByPath[$path])) {
            throw new \InvalidArgumentException(\sprintf('The category path "%s" is defined more than once.', $path));
        }

        $id = Uuid::v5($namespace, 'category:'.$path)->toRfc4122();
        $idsByPath[$path] = $id;
        $categories[] = new DemoCategory($id, $node->name, $node->slug, $parentId, $path);
        foreach ($node->children as $child) {
            $this->addCategory($namespace, $child, $id, $path, $categories, $idsByPath);
        }
    }

    /**
     * The product of the value lists, the last list varying fastest; a single empty combination without lists.
     *
     * @param list<non-empty-list<string>> $axisValues
     *
     * @return list<list<string>>
     */
    private function combinations(array $axisValues): array
    {
        $combinations = [[]];
        foreach ($axisValues as $values) {
            $next = [];
            foreach ($combinations as $combination) {
                foreach ($values as $value) {
                    $next[] = [...$combination, $value];
                }
            }
            $combinations = $next;
        }

        return $combinations;
    }

    /**
     * The own description of the model in whole, or its sentence followed by the paragraphs of the type; paragraphs are
     * separated by a blank line.
     *
     * @param array{name: string, description: string, parameters: list<array{name: string, value: string}>, fullDescription: list<string>} $model
     */
    private function description(DemoProductTemplate $template, array $model): string
    {
        $paragraphs = [] !== $model['fullDescription'] ? $model['fullDescription'] : [$model['description'], ...$template->description];

        return implode("\n\n", $paragraphs);
    }

    /**
     * The parameters of the type; one of the model with the same name (by the key of the domain, ProductParameter::keyOfName) takes its place,
     * the others follow. A name repeated within the parameters of the model, or of the type, stays repeated for the
     * domain to refuse.
     *
     * @param array{name: string, description: string, parameters: list<array{name: string, value: string}>, fullDescription: list<string>} $model
     *
     * @return list<array{name: string, value: string}>
     */
    private function parameters(DemoProductTemplate $template, array $model): array
    {
        $parameters = $template->parameters;
        $ofType = [];
        foreach ($parameters as $position => $parameter) {
            $ofType[$this->nameKey($parameter['name'])] ??= $position;
        }

        $ofModel = [];
        foreach ($model['parameters'] as $parameter) {
            $key = $this->nameKey($parameter['name']);
            if (isset($ofType[$key]) && !isset($ofModel[$key])) {
                $parameters[$ofType[$key]] = $parameter;
            } else {
                $parameters[] = $parameter;
            }
            $ofModel[$key] = true;
        }

        return $parameters;
    }

    private function nameKey(string $name): string
    {
        return ProductParameter::keyOfName($name);
    }

    /**
     * @param list<string> $values
     */
    private function variantKey(string $name, array $values): string
    {
        try {
            return VariantKey::of($name, VariantValues::fromList($values));
        } catch (\DomainException $e) {
            throw new \InvalidArgumentException(\sprintf('The demo product "%s" has an invalid variant: %s', ProductSlug::of($name), $e->getMessage()), 0, $e);
        }
    }

    /**
     * @param array<string, string> $idsByPath
     */
    private function categoryId(array $idsByPath, string $path): string
    {
        return $idsByPath[$path] ?? throw new \InvalidArgumentException(\sprintf('Unknown category path "%s".', $path));
    }

    /**
     * @return list<array{file: string, alt: string}>
     */
    private function images(DemoProductTemplate $template, string $brand, string $model, int $index, int $imagelessEvery): array
    {
        $own = $template->imagesOf($brand, $model);
        if (null !== $own) {
            return $own;
        }
        if (0 === ($index + 1) % $imagelessEvery) {
            return [];
        }

        return [$template->images[$index % \count($template->images)]];
    }
}
