<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Persistence model of the Promotion aggregate. Only DoctrinePromotionRepository maps it to and from the domain. The
 * migration adds the CHECK constraints (start before end, the benefit and the scope of the type, an actor with both its
 * id and name) and makes the index of the list descending by start, as the mapping cannot say.
 */
#[ORM\Entity]
#[ORM\Table(name: 'pricing_promotion')]
#[ORM\Index(name: 'pricing_promotion_starts_at_id_idx', columns: ['starts_at', 'id'])]
#[ORM\Index(name: 'pricing_promotion_category_ends_at_idx', columns: ['ends_at'], options: ['where' => '(category_id IS NOT NULL)'])]
#[ORM\Index(name: 'pricing_promotion_cart_ends_at_idx', columns: ['ends_at'], options: ['where' => "((type)::text = 'cart'::text)"])]
class PromotionRecord
{
    #[ORM\Column(length: 100)]
    public string $name;

    /** `catalog` or `cart`. */
    #[ORM\Column(length: 8)]
    public string $type;

    /** `percent`, `amount` or `free_delivery`. */
    #[ORM\Column(length: 16)]
    public string $benefitKind;

    /** The percent, the amount in grosze, null for the free delivery. */
    #[ORM\Column(nullable: true)]
    public ?int $benefitValue = null;

    #[ORM\Column(type: 'guid', nullable: true)]
    public ?string $categoryId = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    public ?int $minimumOrderGross = null;

    #[ORM\Column]
    public bool $combinesWithCatalog;

    #[ORM\Column]
    public bool $combinesWithCart;

    #[ORM\Column]
    public bool $combinesWithCode;

    #[ORM\Column]
    public bool $combinesWithFreeDelivery;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $startsAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $endsAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    public ?string $createdById = null;

    #[ORM\Column(nullable: true)]
    public ?string $createdByName = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    public ?string $updatedById = null;

    #[ORM\Column(nullable: true)]
    public ?string $updatedByName = null;

    /** Optimistic locking: the versioned UPDATE compares with the value set here before the flush. */
    #[ORM\Version]
    #[ORM\Column(type: Types::BIGINT)]
    public int $version = 1;

    /** @var Collection<int, PromotionVariantRecord> */
    #[ORM\OneToMany(targetEntity: PromotionVariantRecord::class, mappedBy: 'promotion', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['variantId' => 'ASC'])]
    public Collection $variants;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
    ) {
        $this->variants = new ArrayCollection();
    }
}
