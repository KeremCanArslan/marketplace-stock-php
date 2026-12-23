<?php

declare(strict_types=1);

namespace MarketplaceStock;

final readonly class Order
{
    /** @param non-empty-list<array{sku: string, quantity: int}> $lines */
    public function __construct(
        public string $channel,
        public string $externalId,
        public array $lines,
    ) {
    }

    /**
     * Quantity per SKU, in the one order every transaction locks products in.
     *
     * @return array<array-key, int> PHP turns a key such as "1001" into an int
     */
    public function quantityBySku(): array
    {
        $quantities = [];
        foreach ($this->lines as ['sku' => $sku, 'quantity' => $quantity]) {
            $quantities[$sku] = ($quantities[$sku] ?? 0) + $quantity;
        }
        ksort($quantities, SORT_STRING);

        return $quantities;
    }
}
