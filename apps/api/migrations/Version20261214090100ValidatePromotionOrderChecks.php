<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214090100ValidatePromotionOrderChecks extends AbstractMigration
{
    private const array CHECKS = [
        ['ordering_order', 'ordering_order_cart_promotion_check'],
        ['ordering_order', 'ordering_order_free_delivery_promotion_check'],
        ['ordering_order_line', 'ordering_order_line_promotion_check'],
    ];

    public function getDescription(): string
    {
        return 'Validate the CHECK constraints of the promotion copies of orders added NOT VALID by Version20261214090000AddPromotionKinds.';
    }

    public function up(Schema $schema): void
    {
        // A scan under SHARE UPDATE EXCLUSIVE: reads and writes of orders go on (apps/api/CLAUDE.md).
        foreach (self::CHECKS as [$table, $check]) {
            $this->addSql(\sprintf('ALTER TABLE %s VALIDATE CONSTRAINT %s', $table, $check));
        }
    }

    public function down(Schema $schema): void
    {
        // A validated constraint cannot be made NOT VALID again; the down() of Version20261214090000AddPromotionKinds
        // drops or replaces the constraints.
        $this->addSql('SELECT 1');
    }
}
