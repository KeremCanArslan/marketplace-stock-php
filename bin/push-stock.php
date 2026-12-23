<?php

declare(strict_types=1);

// Run from cron. Overlapping runs are safe: each row is leased to one worker.

require __DIR__ . '/../src/bootstrap.php';

use MarketplaceStock\ChannelQueue;
use MarketplaceStock\ConsoleClient;
use MarketplaceStock\Database;
use MarketplaceStock\StockPusher;

$clients = [];
foreach (ChannelQueue::CHANNELS as $channel) {
    $clients[$channel] = new ConsoleClient($channel);
}

$failures = (new StockPusher(new ChannelQueue(Database::fromEnvironment()), $clients))->run();
exit($failures === 0 ? 0 : 1);
