<?php

declare(strict_types=1);

use MarketplaceStock\ChannelClient;
use MarketplaceStock\ChannelQueue;
use MarketplaceStock\Database;
use MarketplaceStock\Order;
use MarketplaceStock\StockReservation;

require __DIR__ . '/../src/bootstrap.php';

final class CallbackClient implements ChannelClient
{
    public function __construct(private readonly Closure $callback)
    {
    }

    #[\Override]
    public function setQuantity(string $sku, int $quantity): void
    {
        ($this->callback)($sku, $quantity);
    }
}

function check(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("$what: expected " . json_encode($expected) . ', got ' . json_encode($actual));
    }
}

/** @param array<array-key, int> $products quantity by SKU */
function resetDatabase(array $products): Database
{
    $database = Database::fromEnvironment();
    foreach (['channel_updates', 'order_lines', 'orders', 'products'] as $table) {
        $database->query("DELETE FROM $table");
    }
    foreach ($products as $sku => $available) {
        $database->query('INSERT INTO products (sku, available) VALUES (?, ?)', [(string) $sku, $available]);
    }

    return $database;
}

/** @param list<array{string, int}> $lines */
function order(string $id, array $lines, string $channel = 'shopify'): Order
{
    return new Order($channel, $id, array_map(fn ($line) => ['sku' => $line[0], 'quantity' => $line[1]], $lines));
}

function reservation(Database $database): StockReservation
{
    return new StockReservation($database, new ChannelQueue($database));
}

function available(Database $database, string $sku): int
{
    return $database->query('SELECT available FROM products WHERE sku = ?', [$sku])->fetch_column();
}

function countRows(Database $database, string $table): int
{
    return $database->query("SELECT COUNT(*) FROM $table")->fetch_column();
}

/**
 * Runs one PHP process per job. All of them connect first and report ready; then they get
 * the same start time and spin until it is reached, so the work really overlaps.
 *
 * @param list<list<string>> $jobs arguments for worker.php
 * @return list<string> what each process printed
 */
function runParallel(array $jobs): array
{
    $processes = [];
    foreach ($jobs as $job) {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/worker.php', ...$job],
            [['pipe', 'r'], ['pipe', 'w'], STDERR],
            $pipes,
        );
        $processes[] = [$process, $pipes];
    }
    foreach ($processes as [, $pipes]) {
        check("ready\n", fgets($pipes[1]), 'worker start');
    }
    $start = microtime(true) + 0.05;
    foreach ($processes as [, $pipes]) {
        fwrite($pipes[0], "$start\n");
    }

    $outputs = [];
    foreach ($processes as [$process, $pipes]) {
        $outputs[] = trim(stream_get_contents($pipes[1]));
        check(0, proc_close($process), 'worker exit code');
    }

    return $outputs;
}
