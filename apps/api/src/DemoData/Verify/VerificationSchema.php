<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Adds the table of the recorded verification (VerifiedState) to the schema Doctrine generates from the mapping (it
 * has no entity), so doctrine:schema:validate and the migration diff know it instead of dropping it. The migration
 * creates it (with the check that the table holds one row).
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final readonly class VerificationSchema
{
    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();
        if ($schema->hasTable('demo_data_verification')) {
            return;
        }
        $table = $schema->createTable('demo_data_verification');
        $table->addColumn('id', 'smallint');
        $table->addColumn('full_at', 'datetimetz_immutable', ['precision' => 6]);
        $table->addColumn('through_at', 'datetimetz_immutable', ['precision' => 6]);
        $table->setPrimaryKey(['id']);
    }
}
