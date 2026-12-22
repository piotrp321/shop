<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Persistence model of the Product aggregate. Only DoctrineProductRepository maps it to and from the domain.
 */
#[ORM\Entity]
#[ORM\Table(name: 'catalog_product')]
#[ORM\UniqueConstraint(name: self::PUBLIC_ID_CONSTRAINT, columns: ['public_id'])]
#[ORM\UniqueConstraint(name: self::CODE_CONSTRAINT, columns: ['code'])]
#[ORM\Index(name: 'catalog_product_primary_category_id_idx', columns: ['primary_category_id'])]
// The migration makes this one a GIN index with gin_trgm_ops (pg_trgm) for substring search of the name; the mapping
// cannot express an access method or operator class.
#[ORM\Index(name: 'catalog_product_name_trgm_idx', columns: ['name'])]
#[ORM\Index(name: 'catalog_product_name_id_idx', columns: ['name', 'id'])]
// The predicate as PostgreSQL reports it, so the mapping and the migrated schema compare equal.
#[ORM\Index(name: 'catalog_product_draft_name_id_idx', columns: ['name', 'id'], options: ['where' => "((status)::text = 'draft'::text)"])]
// The sort by the last change: (updated_at, id), whole and of the drafts. Both are created CONCURRENTLY by the
// migration, which the mapping cannot express.
#[ORM\Index(name: 'catalog_product_updated_at_id_idx', columns: ['updated_at', 'id'])]
#[ORM\Index(name: 'catalog_product_draft_updated_at_id_idx', columns: ['updated_at', 'id'], options: ['where' => "((status)::text = 'draft'::text)"])]
#[ORM\Index(name: 'catalog_product_without_images_idx', columns: ['id'], options: ['where' => "(images = '[]'::jsonb)"])]
// The covering index of the reads of the offers, (id) INCLUDE (primary_category_id, variant_axes, tax_class, status),
// built CONCURRENTLY by the migration. The schema tool reads the included columns as columns of the index, so the mapping
// lists them too.
#[ORM\Index(name: 'catalog_product_offer_idx', columns: ['id', 'primary_category_id', 'variant_axes', 'tax_class', 'status'])]
class ProductRecord
{
    public const string PUBLIC_ID_CONSTRAINT = 'catalog_product_public_id_key';
    public const string CODE_CONSTRAINT = 'catalog_product_code_key';
    /** PostgreSQL's default name of the primary key constraint of the table. */
    public const string PRIMARY_KEY_CONSTRAINT = 'catalog_product_pkey';

    /**
     * The public number of the product (docs/features/storefront-urls/spec.md): an identity column GENERATED ALWAYS,
     * so PostgreSQL gives it on insert and refuses any other value; Doctrine reads it back after the insert and never
     * writes it. Typed as the mapping reads it: the sequence ends at 2^53 - 1, within an int.
     */
    #[ORM\Column(type: Types::BIGINT, insertable: false, updatable: false, generated: 'INSERT')]
    public int $publicId;

    /** The code of the product (CSV-TRANSFER, K1); null only for a product stored before the code. */
    #[ORM\Column(length: 40, nullable: true)]
    public ?string $code = null;

    #[ORM\Column(length: 200)]
    public string $name;

    #[ORM\Column(length: 500)]
    public string $shortDescription;

    #[ORM\Column(length: 60, options: ['default' => ''])]
    public string $brand = '';

    #[ORM\Column(type: Types::TEXT, options: ['default' => ''])]
    public string $description = '';

    /** @var list<array{name: string, value: string}> in presentation order */
    #[ORM\Column(type: Types::JSONB, options: ['default' => '[]'])]
    public array $parameters = [];

    #[ORM\ManyToOne(targetEntity: CategoryRecord::class)]
    #[ORM\JoinColumn(name: 'primary_category_id', referencedColumnName: 'id', nullable: false)]
    public CategoryRecord $primaryCategory;

    /** @var Collection<int, CategoryRecord> */
    #[ORM\ManyToMany(targetEntity: CategoryRecord::class)]
    #[ORM\JoinTable(name: 'catalog_product_category')]
    #[ORM\JoinColumn(name: 'product_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'category_id', referencedColumnName: 'id')]
    public Collection $additionalCategories;

    #[ORM\Column(length: 32)]
    public string $taxClass;

    /** @var list<array{key: string, alt: string}> in position order */
    #[ORM\Column(type: Types::JSONB)]
    public array $images;

    /** @var list<string> names of the variant axes, in order */
    #[ORM\Column(type: Types::JSONB)]
    public array $variantAxes = [];

    /** @var Collection<int, ProductVariantRecord> in position order */
    #[ORM\OneToMany(targetEntity: ProductVariantRecord::class, mappedBy: 'product', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    public Collection $variants;

    /** A ProductStatus value. */
    #[ORM\Column(length: 16)]
    public string $status;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $firstPublishedAt = null;

    /** The staff member (`sub` of the backoffice token) of the last write that raised the version; null for the seed. */
    #[ORM\Column(nullable: true)]
    public ?string $updatedBy = null;

    /** The time of the last write that raised the version. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $updatedAt;

    /** Doctrine optimistic locking; the domain gets it as the version the product was read at. */
    #[ORM\Version]
    #[ORM\Column(type: Types::BIGINT)]
    public int $version = 1;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
    ) {
        $this->additionalCategories = new ArrayCollection();
        $this->variants = new ArrayCollection();
    }
}
