<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ImportProductHandler
{
    public function __construct(private ProductImport $import)
    {
    }

    /**
     * @return ProductImport::CREATED|ProductImport::CHANGED|ProductImport::UNCHANGED
     *
     * @see ProductImport::run() for the failures
     */
    public function __invoke(ImportProduct $command): string
    {
        return $this->import->run($command, true);
    }
}
