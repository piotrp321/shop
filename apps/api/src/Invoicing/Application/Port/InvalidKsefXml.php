<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

/**
 * The XML of a document broke the schema FA(3): a fault of the mapping, which a retry does not mend.
 */
final class InvalidKsefXml extends \LogicException
{
}
