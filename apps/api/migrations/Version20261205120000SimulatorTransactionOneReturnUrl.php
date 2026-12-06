<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A transaction of the payment simulator has one return URL for both providers: the demo-card adapter opened its
 * sessions with the same success and cancel URL (docs/features/payment/spec.md, "Symulator dostawców").
 */
final class Version20261205120000SimulatorTransactionOneReturnUrl extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'payment_simulator_transaction: one return_url instead of success_url and cancel_url for demo-card.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_simulator_transaction DROP CONSTRAINT payment_simulator_transaction_urls_check');
        $this->addSql('UPDATE payment_simulator_transaction SET return_url = success_url WHERE return_url IS NULL');
        $this->addSql('ALTER TABLE payment_simulator_transaction DROP COLUMN success_url, DROP COLUMN cancel_url, ALTER COLUMN return_url SET NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_simulator_transaction ADD success_url TEXT DEFAULT NULL, ADD cancel_url TEXT DEFAULT NULL, ALTER COLUMN return_url DROP NOT NULL');
        $this->addSql("UPDATE payment_simulator_transaction SET success_url = return_url, cancel_url = return_url, return_url = NULL WHERE provider = 'demo-card'");
        $this->addSql("ALTER TABLE payment_simulator_transaction ADD CONSTRAINT payment_simulator_transaction_urls_check CHECK ((provider = 'demo-transfer' AND return_url IS NOT NULL AND success_url IS NULL AND cancel_url IS NULL) OR (provider = 'demo-card' AND return_url IS NULL AND success_url IS NOT NULL AND cancel_url IS NOT NULL))");
    }
}
