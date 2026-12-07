<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Warehouse\InvalidWarehouse;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseCode;
use App\Inventory\Domain\Warehouse\WarehouseName;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The rules of the bodies of the warehouse writes, each field with at most one Polish violation: the types here, the
 * code and the name by the value objects of the domain (applied, not copied).
 */
final class WarehouseBodyRules
{
    public const string CODE = 'Kod magazynu jest wymagany.';
    public const string NAME = 'Nazwa magazynu jest wymagana.';
    public const string PRIORITY = 'Priorytet musi być liczbą od 1 do '.Warehouse::MAX_PRIORITY.'.';
    public const string VERSION = 'Wersja magazynu musi być liczbą całkowitą.';

    public const array CODE_VALUE = [self::class, 'code'];
    public const array NAME_VALUE = [self::class, 'name'];

    public static function code(mixed $value, ExecutionContextInterface $context): void
    {
        if (\is_string($value)) {
            self::apply($context, static fn () => WarehouseCode::fromString($value));
        }
    }

    public static function name(mixed $value, ExecutionContextInterface $context): void
    {
        if (\is_string($value)) {
            self::apply($context, static fn () => WarehouseName::fromString($value));
        }
    }

    /**
     * @param \Closure(): mixed $build the value object of the field; its refusal is the violation at the field
     */
    private static function apply(ExecutionContextInterface $context, \Closure $build): void
    {
        try {
            $build();
        } catch (InvalidWarehouse $refused) {
            $context->buildViolation($refused->getMessage())->addViolation();
        }
    }
}
