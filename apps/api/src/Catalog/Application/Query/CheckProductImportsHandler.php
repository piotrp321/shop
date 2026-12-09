<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Command\ProductImport;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class CheckProductImportsHandler
{
    public function __construct(private ProductImport $import)
    {
    }

    /**
     * @return list<string|\DomainException> the outcome of each command, or the rule of the domain that refuses it
     */
    public function __invoke(CheckProductImports $query): array
    {
        $results = [];
        foreach ($query->commands as $command) {
            try {
                $results[] = $this->import->run($command, false);
            } catch (\DomainException $refused) {
                $results[] = $refused;
            }
        }

        return $results;
    }
}
