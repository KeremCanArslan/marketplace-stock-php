<?php

declare(strict_types=1);

use MarketplaceStock\Database;
use MarketplaceStock\OrderStatus;

/** @return array<string, int> number of orders by reported status */
function placeInParallel(array $orders): array
{
    $outputs = runParallel(array_map(fn ($order) => ['order', json_encode($order)], $orders));

    return array_count_values(array_map(fn ($output) => json_decode($output, true)['status'], $outputs));
}

test('several lines, one SKU twice and a numeric SKU are reserved together', function (): void {
    $db = resetDatabase(['A' => 5, '1001' => 5]);
    $result = reservation($db)->place(order('1', [['A', 2], ['1001', 1], ['A', 3]]));
    check(OrderStatus::Reserved, $result['status'], 'status');
    check([0, 4], [available($db, 'A'), available($db, '1001')], 'stock');
    check(3, countRows($db, 'order_lines'), 'lines');
});

test('one SKU on two lines is checked against the sum', function (): void {
    $db = resetDatabase(['A' => 5]);
    $result = reservation($db)->place(order('1', [['A', 3], ['A', 3]]));
    check(OrderStatus::OutOfStock, $result['status'], 'status');
    check(5, available($db, 'A'), 'stock');
});

test('if one line is short nothing is reserved, but the order is recorded', function (): void {
    $db = resetDatabase(['A' => 5, 'B' => 1]);
    $result = reservation($db)->place(order('1', [['A', 1], ['B', 2]]));
    check(OrderStatus::OutOfStock, $result['status'], 'status');
    check([5, 1], [available($db, 'A'), available($db, 'B')], 'stock');
    check([1, 2, 0], [countRows($db, 'orders'), countRows($db, 'order_lines'), countRows($db, 'channel_updates')], 'rows');
});

test('an unknown SKU has its own status, and SKUs are case sensitive', function (): void {
    $db = resetDatabase(['A' => 5]);
    $result = reservation($db)->place(order('1', [['A', 1], ['a', 1]]));
    check(OrderStatus::UnknownSku, $result['status'], 'status');
    check(5, available($db, 'A'), 'stock');
});

test('the same order twice, then 10 times at once, takes stock once', function (): void {
    $db = resetDatabase(['A' => 50]);
    check(false, reservation($db)->place(order('1', [['A', 1]]))['duplicate'], 'first delivery');
    $second = reservation($db)->place(order('1', [['A', 1]]));
    check(['status' => OrderStatus::Reserved, 'duplicate' => true], $second, 'second delivery');

    check(['reserved' => 10], placeInParallel(array_fill(0, 10, ['2', [['A', 1]]])), 'parallel deliveries');
    // Without a known SKU there is no product lock, so only the unique key is left.
    check(['unknown_sku' => 10], placeInParallel(array_fill(0, 10, ['3', [['X', 1]]])), 'without product lock');
    check([3, 48], [countRows($db, 'orders'), available($db, 'A')], 'orders and stock');
});

test('20 processes want the last 5: 5 get one, 15 do not', function (): void {
    $db = resetDatabase(['A' => 5]);
    $statuses = placeInParallel(array_map(fn ($n) => ["$n", [['A', 1]]], range(1, 20)));
    ksort($statuses);
    check(['out_of_stock' => 15, 'reserved' => 5], $statuses, 'statuses');
    check(0, available($db, 'A'), 'stock');
});

test('control: the same 20 processes without a lock oversell', function (): string {
    resetDatabase(['A' => 5]);
    $accepted = array_count_values(runParallel(array_fill(0, 20, ['naive', 'A'])))['reserved'] ?? 0;
    if ($accepted <= 5) {
        throw new RuntimeException("Only $accepted accepted: the processes do not overlap");
    }

    return "$accepted orders accepted for 5 items";
});

test('parallel orders for A+B and B+A finish without a deadlock and the totals match', function (): void {
    $db = resetDatabase(['A' => 100, 'B' => 100]);
    // Deadlocks are retried, so a wrong lock order would only show in the server's counter.
    $deadlocks = function () use ($db): int {
        $row = $db->query("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->fetch_row();
        if ($row === null) {
            throw new RuntimeException('Missing Innodb_deadlocks status');
        }

        return (int) $row[1];
    };
    $before = $deadlocks();
    $orders = array_map(fn ($n) => ["$n", $n % 2 ? [['A', 1], ['B', 2]] : [['B', 2], ['A', 1]]], range(1, 20));
    check(['reserved' => 20], placeInParallel($orders), 'statuses');
    check([80, 60], [available($db, 'A'), available($db, 'B')], 'stock');
    check($before, $deadlocks(), 'deadlocks');
});

test('a real deadlock is retried and both transactions finish', function (): void {
    $db = resetDatabase(['A' => 10, 'B' => 10]);
    $directory = sys_get_temp_dir() . '/marketplace-stock-' . bin2hex(random_bytes(6));
    mkdir($directory);
    try {
        $attempts = runParallel([['deadlock', "A,B,$directory"], ['deadlock', "B,A,$directory"]]);
    } finally {
        array_map(unlink(...), glob("$directory/*"));
        rmdir($directory);
    }
    check(3, array_sum($attempts), 'attempts of both together');
    check([8, 8], [available($db, 'A'), available($db, 'B')], 'stock');
});

test('a lock timeout is retried a limited number of times, then reported', function (): void {
    $db = resetDatabase(['A' => 5]);
    $db->query('SET SESSION innodb_lock_wait_timeout = 0');
    $attempts = 0;
    $code = null;
    $other = Database::fromEnvironment();
    $other->transaction(function () use ($db, $other, &$attempts, &$code): void {
        $other->query("SELECT 1 FROM products WHERE sku = 'A' FOR UPDATE");
        try {
            $db->transaction(function () use ($db, &$attempts): void {
                $attempts++;
                $db->query("SELECT 1 FROM products WHERE sku = 'A' FOR UPDATE");
            });
        } catch (mysqli_sql_exception $error) {
            $code = $error->getCode();
        }
    });
    check([Database::MAX_ATTEMPTS, 1205], [$attempts, $code], 'attempts and error');
});
