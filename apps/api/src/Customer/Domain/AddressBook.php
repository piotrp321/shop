<?php

declare(strict_types=1);

namespace App\Customer\Domain;

/**
 * The saved addresses of one customer (`sub` of the token of the `shop` realm; docs/features/checkout-delivery/
 * spec.md, D1–D3): at most LIMIT addresses and at most one default. The first address becomes the default; removing
 * the default leaves the book without one. The repository loads the whole book under a lock of the customer, so the
 * limit and the one default hold under concurrent writes.
 */
final class AddressBook
{
    public const int LIMIT = 20;

    /**
     * @param array<string, SavedAddress> $addresses by id, oldest first
     */
    private function __construct(
        private readonly string $customerId,
        private array $addresses,
        private ?string $defaultId,
    ) {
    }

    /**
     * @param list<SavedAddress> $addresses oldest first
     */
    public static function reconstitute(string $customerId, array $addresses, ?string $defaultId): self
    {
        $byId = [];
        foreach ($addresses as $address) {
            $byId[$address->id] = $address;
        }

        return new self($customerId, $byId, $defaultId);
    }

    /**
     * @throws AddressLimitReached
     */
    public function add(string $id, Address $address, \DateTimeImmutable $now): SavedAddress
    {
        if (\count($this->addresses) >= self::LIMIT) {
            throw new AddressLimitReached();
        }
        $saved = new SavedAddress($id, $address, $now);
        if ([] === $this->addresses) {
            $this->defaultId = $id;
        }
        $this->addresses[$id] = $saved;

        return $saved;
    }

    /**
     * The address of a placed order, when the customer asked to save it (D3): nothing when the same address is already
     * saved or the book is full, so the order never fails on its address book.
     */
    public function addFromOrder(string $id, Address $address, \DateTimeImmutable $now): void
    {
        foreach ($this->addresses as $saved) {
            if ($saved->address->equals($address)) {
                return;
            }
        }
        if (\count($this->addresses) < self::LIMIT) {
            $this->add($id, $address, $now);
        }
    }

    /**
     * @throws AddressNotFound
     */
    public function change(string $id, Address $address): SavedAddress
    {
        $saved = $this->get($id);
        $this->addresses[$saved->id] = new SavedAddress($saved->id, $address, $saved->createdAt);

        return $this->addresses[$saved->id];
    }

    /**
     * @throws AddressNotFound
     */
    public function remove(string $id): void
    {
        $saved = $this->get($id);
        unset($this->addresses[$saved->id]);
        if ($this->defaultId === $saved->id) {
            $this->defaultId = null;
        }
    }

    /**
     * @throws AddressNotFound
     */
    public function makeDefault(string $id): void
    {
        $this->defaultId = $this->get($id)->id;
    }

    /**
     * @throws AddressNotFound
     */
    public function get(string $id): SavedAddress
    {
        return $this->addresses[strtolower($id)] ?? throw new AddressNotFound();
    }

    public function customerId(): string
    {
        return $this->customerId;
    }

    /**
     * @return list<SavedAddress> oldest first
     */
    public function addresses(): array
    {
        return array_values($this->addresses);
    }

    public function defaultId(): ?string
    {
        return $this->defaultId;
    }
}
