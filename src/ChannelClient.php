<?php

declare(strict_types=1);

namespace MarketplaceStock;

interface ChannelClient
{
    /**
     * Sets the absolute quantity a channel may sell and throws if the channel did not
     * accept it. Sending the same quantity twice must be harmless. An implementation
     * needs a timeout well below ChannelQueue::LEASE_SECONDS.
     */
    public function setQuantity(string $sku, int $quantity): void;
}
