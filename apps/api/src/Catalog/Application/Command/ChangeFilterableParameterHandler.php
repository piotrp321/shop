<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Audit\CatalogAudit;
use App\Catalog\Application\Port\CategoryReindexBatches;
use App\Catalog\Application\Port\CategoryReindexRuns;
use App\Catalog\Application\Port\FilterableParameters;
use App\Catalog\Domain\Product\ProductParameter;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Domain\Text;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A change of the list of filterable parameters and the run that reindexes the products with the parameter, in one
 * transaction of command.bus: the list, the run and its first batch are committed together or not at all. The list is
 * locked first, so two changes go one after another (the limit holds, and the second run reads the list of both). The
 * store sees the change when the run ends (its last batch invalidates the catalog).
 */
final readonly class ChangeFilterableParameterHandler
{
    public function __construct(
        private FilterableParameters $parameters,
        private CategoryReindexRuns $runs,
        private CategoryReindexBatches $batches,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws FilterableParametersFull
     * @throws FilterableParameterExists
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function add(AddFilterableParameter $command): void
    {
        $name = Text::normalize($command->name);
        $this->parameters->lock();
        $names = $this->parameters->all();
        if (null !== self::listed($names, $name)) {
            throw new FilterableParameterExists();
        }
        if (\count($names) >= AddFilterableParameter::MAX_NAMES) {
            throw new FilterableParametersFull();
        }
        if (!$this->parameters->insert($name)) {
            throw new FilterableParameterExists();
        }
        $this->audit->record(AuditChange::created(CatalogAudit::filterableParameter(), $name, $name, ['name' => $name]));
        $this->reindex($name);
    }

    /**
     * @throws FilterableParameterNotFound
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function remove(RemoveFilterableParameter $command): void
    {
        $this->parameters->lock();
        // Only a listed name reaches the database: a name from the path may hold any character (NUL included).
        $listed = self::listed($this->parameters->all(), $command->name);
        if (null === $listed || !$this->parameters->remove($listed)) {
            throw new FilterableParameterNotFound();
        }
        $this->audit->record(AuditChange::deleted(CatalogAudit::filterableParameter(), $listed, $listed, ['name' => $listed]));
        $this->reindex($listed);
    }

    /**
     * The name of the list with the comparison key of $name, if any.
     *
     * @param list<string> $names
     */
    private static function listed(array $names, string $name): ?string
    {
        $key = ProductParameter::keyOfName($name);
        foreach ($names as $listed) {
            if (ProductParameter::keyOfName($listed) === $key) {
                return $listed;
            }
        }

        return null;
    }

    private function reindex(string $name): void
    {
        $this->batches->send($this->runs->startForParameter(ProductParameter::keyOfName($name)), 0);
    }
}
