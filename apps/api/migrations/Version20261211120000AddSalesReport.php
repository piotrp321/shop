<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The read models of the sales report (docs/features/sales-reports/spec.md): the net, the pieces and the refunds of
 * every hour in ordering_sales_hour, and the sales of every product per day of the Polish calendar. Schema only: the
 * rows are written anew by ordering:read-models:rebuild (bin/generate-demo runs it).
 */
final class Version20261211120000AddSalesReport extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ordering_sales_hour: net, quantity, refund_gross, refund_net; ordering_sales_product_day; the index of the completed refunds of the returns.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_sales_hour ADD net BIGINT DEFAULT 0 NOT NULL, ADD quantity BIGINT DEFAULT 0 NOT NULL, ADD refund_gross BIGINT DEFAULT 0 NOT NULL, ADD refund_net BIGINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE ordering_sales_hour DROP CONSTRAINT ordering_sales_hour_totals_check');
        $this->addSql('ALTER TABLE ordering_sales_hour ADD CONSTRAINT ordering_sales_hour_totals_check CHECK (order_count >= 0 AND gross >= 0 AND net >= 0 AND quantity >= 0 AND refund_gross >= 0 AND refund_net >= 0)');
        $this->addSql('CREATE TABLE ordering_sales_product_day (day DATE NOT NULL, product_id UUID NOT NULL, quantity BIGINT NOT NULL, net BIGINT NOT NULL, gross BIGINT NOT NULL, PRIMARY KEY (day, product_id), CONSTRAINT ordering_sales_product_day_totals_check CHECK (quantity > 0 AND net >= 0 AND gross >= 0))');
        $this->addSql('CREATE INDEX ordering_order_return_refund_completed_at_idx ON ordering_order_return (refund_completed_at) WHERE refund_completed_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX ordering_order_return_refund_completed_at_idx');
        $this->addSql('DROP TABLE ordering_sales_product_day');
        $this->addSql('ALTER TABLE ordering_sales_hour DROP CONSTRAINT ordering_sales_hour_totals_check');
        $this->addSql('ALTER TABLE ordering_sales_hour ADD CONSTRAINT ordering_sales_hour_totals_check CHECK (order_count >= 0 AND gross >= 0)');
        $this->addSql('ALTER TABLE ordering_sales_hour DROP net, DROP quantity, DROP refund_gross, DROP refund_net');
    }
}
