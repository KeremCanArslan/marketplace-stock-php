<?php

declare(strict_types=1);

namespace MarketplaceStock;

/** Prints what a real client would send. */
final class ConsoleClient implements ChannelClient
{
    public function __construct(private readonly string $channel)
    {
    }

    #[\Override]
    public function setQuantity(string $sku, int $quantity): void
    {
        printf("%-8s %s = %d\n", $this->channel, $sku, $quantity);
    }
}
