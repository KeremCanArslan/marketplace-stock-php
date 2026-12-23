<?php

declare(strict_types=1);

namespace MarketplaceStock;

use Throwable;

final class StockPusher
{
    /** @param array<string, ChannelClient> $clients by channel name */
    public function __construct(
        private readonly ChannelQueue $queue,
        private readonly array $clients,
    ) {
    }

    /** Sends every row that is due and returns the number of failed calls. */
    public function run(): int
    {
        $failures = 0;
        while (($update = $this->queue->claim()) !== null) {
            try {
                $this->clients[$update->channel]->setQuantity($update->sku, $update->quantity);
            } catch (Throwable $error) {
                $failures++;
                error_log("Push of $update->sku to $update->channel failed: {$error->getMessage()}");
                $this->queue->markFailed($update, $error->getMessage());
                continue;
            }
            $this->queue->markSent($update);
        }

        return $failures;
    }
}
