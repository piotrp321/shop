<?php

declare(strict_types=1);

namespace App\Catalog\Application\Sitemap;

use App\Catalog\Domain\Product\ProductId;

/**
 * The range of product ids of one sitemap chunk: from `from` inclusive to `to` exclusive, either end open (null).
 * Its text, base64url without padding of a JSON object `{"f": id|null, "t": id|null}`, names the file of the chunk
 * (/sitemaps/products/<key>.xml), so the format is a part of the public addresses of the sitemap. The measurement script infra/k8s/scripts/load.sh decodes it in SQL (chunk_stock_sql), so a change of the format needs
 * a change of that function and of the tests of the format (SitemapChunkKeyTest, infra/k8s/tests/test_load_script.py).
 */
final readonly class SitemapChunkKey
{
    private function __construct(
        public ?string $from,
        public ?string $to,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when an end is not a UUID or the start is not below the end
     */
    public static function between(?string $from, ?string $to): self
    {
        $from = null === $from ? null : ProductId::fromString($from)->toString();
        $to = null === $to ? null : ProductId::fromString($to)->toString();
        // Lower-case UUID text sorts like the uuid type, which orders the products.
        if (null !== $from && null !== $to && $from >= $to) {
            throw new \InvalidArgumentException('The start of a chunk must be below its end.');
        }

        return new self($from, $to);
    }

    public function encode(): string
    {
        return rtrim(strtr(base64_encode(json_encode(['f' => $this->from, 't' => $this->to], \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }
}
