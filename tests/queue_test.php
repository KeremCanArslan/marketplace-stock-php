<?php

declare(strict_types=1);

use MarketplaceStock\ChannelQueue;
use MarketplaceStock\Database;
use MarketplaceStock\StockPusher;

/** @param Closure(string, string, int): void $onCall gets channel, SKU and quantity */
function pusher(Database $db, Closure $onCall): StockPusher
{
    $clients = [];
    foreach (ChannelQueue::CHANNELS as $channel) {
        $clients[$channel] = new CallbackClient(fn (string $sku, int $quantity) => $onCall($channel, $sku, $quantity));
    }

    return new StockPusher(new ChannelQueue($db), $clients);
}

function row(Database $db, string $channel): array
{
    return $db->query(
        'SELECT status, attempts, quantity, last_error, ROUND(TIMESTAMPDIFF(MICROSECOND, NOW(6), next_attempt_at) / 1e6) AS due_in
         FROM channel_updates WHERE channel = ?',
        [$channel],
    )->fetch_assoc();
}

/** Moves the clock of the queue forward instead of waiting. */
function skipSeconds(Database $db, int $seconds): void
{
    $db->query('UPDATE channel_updates SET next_attempt_at = next_attempt_at - INTERVAL ? SECOND', [$seconds]);
}

test('two sales leave one row per other channel with the last quantity', function (): void {
    $db = resetDatabase(['A' => 10]);
    reservation($db)->place(order('1', [['A', 1]]));
    reservation($db)->place(order('2', [['A', 1]]));
    $sent = [];
    pusher($db, function (...$call) use (&$sent): void {
        $sent[] = $call;
    })->run();
    sort($sent);
    check([['amazon', 'A', 8], ['ebay', 'A', 8]], $sent, 'calls');
});

test('a waiting update for the selling channel is replaced as well', function (): void {
    $db = resetDatabase(['A' => 10]);
    reservation($db)->place(order('1', [['A', 1]], 'ebay'));
    check(9, row($db, 'shopify')['quantity'], 'waiting for Shopify');
    reservation($db)->place(order('2', [['A', 1]], 'shopify'));
    check(8, row($db, 'shopify')['quantity'], 'after a Shopify order');
});

test('a sale during the call sends the new quantity too, without a lock wait', function (): void {
    $db = resetDatabase(['A' => 10]);
    $other = Database::fromEnvironment();
    $other->query('SET SESSION innodb_lock_wait_timeout = 0');
    reservation($db)->place(order('1', [['A', 1]]));
    $sent = [];
    pusher($db, function (string $channel, string $sku, int $quantity) use ($other, &$sent): void {
        $sent[$channel][] = $quantity;
        if ($channel === 'ebay' && $quantity === 9) {
            reservation($other)->place(order('2', [['A', 1]]));
            check(true, row($other, 'ebay')['due_in'] > 0, 'row is still leased to this worker');
        }
    })->run();
    check([9, 8], $sent['ebay'], 'calls to eBay');
    check(8, end($sent['amazon']), 'last call to Amazon');
    check(['sent', 'sent'], [row($db, 'ebay')['status'], row($db, 'amazon')['status']], 'status');
});

test('a failing channel backs off, ends as failed and does not stop the others', function (): void {
    $db = resetDatabase(['A' => 10]);
    reservation($db)->place(order('1', [['A', 1]]));
    $pusher = pusher($db, function (string $channel): void {
        if ($channel === 'ebay') {
            throw new RuntimeException('eBay is down');
        }
    });
    $delays = [];
    for ($attempt = 1; $attempt < ChannelQueue::MAX_ATTEMPTS; $attempt++) {
        check(1, $pusher->run(), 'failed calls');
        check(0, $pusher->run(), 'calls before the delay is over');
        $delays[] = $delay = (int) row($db, 'ebay')['due_in'];
        skipSeconds($db, $delay + 1);
    }
    check([30, 60, 120, 240], $delays, 'delays');
    check('sent', row($db, 'amazon')['status'], 'Amazon');

    $pusher->run();
    $row = row($db, 'ebay');
    check(['failed', 5, 'eBay is down'], [$row['status'], $row['attempts'], $row['last_error']], 'eBay');
    skipSeconds($db, 3600);
    check(0, $pusher->run(), 'calls after giving up');

    reservation($db)->place(order('2', [['A', 1]]));
    check(['pending', 0, 8], array_slice(array_values(row($db, 'ebay')), 0, 3), 'eBay after the next sale');
});

$longPrefix = str_repeat('a', 499);
foreach ([
    'invalid UTF-8' => ["bad \xff byte", 'bad '],
    'a multibyte character at the byte limit' => [$longPrefix . '€', $longPrefix],
] as $case => [$reason, $prefix]) {
    test("a channel error with $case is saved and the next channel is sent", function () use ($reason, $prefix): void {
        $db = resetDatabase(['A' => 10]);
        reservation($db)->place(order('1', [['A', 1]]));
        // Make sure the failing call runs before the other channel.
        $db->query("UPDATE channel_updates SET next_attempt_at = next_attempt_at - INTERVAL 1 SECOND WHERE channel = 'ebay'");

        $pusher = pusher($db, function (string $channel) use ($reason): void {
            if ($channel === 'ebay') {
                throw new RuntimeException($reason);
            }
        });
        check(1, $pusher->run(), 'failed calls');
        check('sent', row($db, 'amazon')['status'], 'Amazon');

        $failed = row($db, 'ebay');
        check(1, $failed['attempts'], 'attempts');
        $message = $failed['last_error'];
        check(true, is_string($message) && str_starts_with($message, $prefix), 'saved error');
        check(true, mb_check_encoding($message, 'UTF-8') && strlen($message) <= 500, 'error encoding and size');
    });
}

test('the row of a dead worker is taken over, and its late result is ignored', function (): void {
    $db = resetDatabase(['A' => 10]);
    $queue = new ChannelQueue($db);
    reservation($db)->place(order('1', [['A', 1]]));
    $db->query("DELETE FROM channel_updates WHERE channel = 'amazon'");

    runParallel([['push-and-die', '']]);
    check(null, $queue->claim(), 'claim during the lease');
    skipSeconds($db, ChannelQueue::LEASE_SECONDS);
    $slow = $queue->claim();
    check('A', $slow?->sku, 'claim after the lease');

    skipSeconds($db, ChannelQueue::LEASE_SECONDS);
    $current = $queue->claim();
    $queue->markFailed($slow, 'too late');
    check(['pending', 0, null], [row($db, 'ebay')['status'], row($db, 'ebay')['attempts'], row($db, 'ebay')['last_error']], 'late result');
    $queue->markSent($current);
    check('sent', row($db, 'ebay')['status'], 'result of the current worker');
});

test('4 workers send 60 updates once each', function (): void {
    $skus = array_map(fn ($n) => "SKU-$n", range(1, 30));
    $db = resetDatabase(array_fill_keys($skus, 10));
    reservation($db)->place(order('1', array_map(fn ($sku) => [$sku, 1], $skus)));

    $outputs = array_filter(runParallel(array_fill(0, 4, ['push', ''])));
    $calls = explode("\n", implode("\n", $outputs));
    check([60, 60], [count($calls), count(array_unique($calls))], 'calls and distinct calls');
    check(true, count($outputs) > 1, 'more than one worker had work');
});
