<?php

declare(strict_types=1);

namespace MarketplaceStock;

final readonly class ChannelUpdate
{
    public function __construct(
        public string $channel,
        public string $sku,
        public int $quantity,
        public int $version,
        public string $claimToken,
    ) {
    }
}
