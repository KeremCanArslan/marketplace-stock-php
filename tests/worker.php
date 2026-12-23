<?php

declare(strict_types=1);

// Child process of runParallel(). Prints its result on standard output.

require __DIR__ . '/support.php';
require __DIR__ . '/NaiveReservation.php';

use MarketplaceStock\ChannelQueue;
use MarketplaceStock\Database;
use MarketplaceStock\StockPusher;

[, $job, $argument] = $argv;
$database = Database::fromEnvironment();

echo "ready\n";
$start = (float) fgets(STDIN);
while (microtime(true) < $start) {
    // Spin: a sleeping process would wake up too unevenly.
}

switch ($job) {
    case 'order': // JSON: [order id, [[sku, quantity], ...]]
        echo json_encode(reservation($database)->place(order(...json_decode($argument, true))));
        break;

    case 'naive':
        echo NaiveReservation::place($database, $argument, 1);
        break;

    case 'push':
        $clients = [];
        foreach (ChannelQueue::CHANNELS as $channel) {
            $clients[$channel] = new CallbackClient(function (string $sku) use ($channel): void {
                usleep(2_000); // a very fast API
                echo "$channel:$sku\n";
            });
        }
        (new StockPusher(new ChannelQueue($database), $clients))->run();
        break;

    case 'push-and-die':
        $die = new CallbackClient(fn () => exit(0));
        (new StockPusher(new ChannelQueue($database), array_fill_keys(ChannelQueue::CHANNELS, $die)))->run();
        break;

    case 'deadlock': // "A,B,directory": lock A, wait until the other process has B, then ask for B
        [$first, $second, $directory] = explode(',', $argument);
        $attempts = 0;
        $database->transaction(function () use ($database, $first, $second, $directory, &$attempts): void {
            $attempts++;
            $lock = 'SELECT available FROM products WHERE sku = ? FOR UPDATE';
            $database->query($lock, [$first]);
            touch("$directory/$first");
            $deadline = hrtime(true) + 5_000_000_000;
            while (!file_exists("$directory/$second")) {
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException("Timed out after 5 seconds waiting for the other worker to lock $second");
                }
                usleep(500);
                clearstatcache();
            }
            $database->query($lock, [$second]);
            $database->query('UPDATE products SET available = available - 1');
        });
        echo $attempts;
        break;
}
