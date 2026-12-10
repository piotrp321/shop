<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * The reason of a request, from the closed list of its kind; `other` belongs to both kinds.
 */
enum ReturnRequestReason: string
{
    case ChangedMind = 'changed_mind';
    case WrongSize = 'wrong_size';
    case NotAsExpected = 'not_as_expected';
    case Damaged = 'damaged';
    case Defective = 'defective';
    case NotAsDescribed = 'not_as_described';
    case WrongItem = 'wrong_item';
    case Other = 'other';

    /**
     * @return list<self>
     */
    public static function of(ReturnRequestKind $kind): array
    {
        return match ($kind) {
            ReturnRequestKind::Withdrawal => [self::ChangedMind, self::WrongSize, self::NotAsExpected, self::Other],
            ReturnRequestKind::Complaint => [self::Damaged, self::Defective, self::NotAsDescribed, self::WrongItem, self::Other],
        };
    }

    public function belongsTo(ReturnRequestKind $kind): bool
    {
        return \in_array($this, self::of($kind), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::ChangedMind => 'Rezygnuję z zakupu',
            self::WrongSize => 'Nie pasuje rozmiar',
            self::NotAsExpected => 'Produkt nie spełnia oczekiwań',
            self::Damaged => 'Produkt uszkodzony',
            self::Defective => 'Produkt wadliwy',
            self::NotAsDescribed => 'Niezgodny z opisem',
            self::WrongItem => 'Otrzymano inny produkt',
            self::Other => 'Inny powód',
        };
    }
}
