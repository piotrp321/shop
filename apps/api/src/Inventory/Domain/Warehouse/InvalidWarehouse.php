<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A code, a name or a priority of a warehouse breaking its rule. The request classes check the same rules first, at
 * the field; this is the line of defence of the domain. The message never contains the submitted value.
 */
final class InvalidWarehouse extends \DomainException implements InvalidInput
{
    public static function code(): self
    {
        return new self(\sprintf('Kod magazynu musi mieć od 1 do %d znaków: litery A–Z, cyfry lub „-”.', WarehouseCode::MAX_LENGTH));
    }

    public static function name(): self
    {
        return new self(\sprintf('Nazwa magazynu musi mieć od 1 do %d znaków, bez znaków sterujących.', WarehouseName::MAX_LENGTH));
    }

    public static function priority(): self
    {
        return new self(\sprintf('Priorytet musi być liczbą od 1 do %d.', Warehouse::MAX_PRIORITY));
    }
}
