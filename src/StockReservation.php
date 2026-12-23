<?php

declare(strict_types=1);

namespace MarketplaceStock;

use mysqli_sql_exception;

final class StockReservation
{
    private const int DUPLICATE_KEY = 1062;

    public function __construct(
        private readonly Database $database,
        private readonly ChannelQueue $queue,
    ) {
    }

    /**
     * Records the order and reserves all of its lines or none of them.
     *
     * @return array{status: OrderStatus, duplicate: bool}
     */
    public function place(Order $order): array
    {
        return $this->database->transaction(function () use ($order): array {
            $wanted = $order->quantityBySku();
            $available = $this->lockProducts(array_map(strval(...), array_keys($wanted)));
            $status = self::decide($wanted, $available);

            if (!$this->recordOrder($order, $status)) {
                return ['status' => $this->recordedStatus($order), 'duplicate' => true];
            }
            if ($status === OrderStatus::Reserved) {
                foreach ($wanted as $sku => $quantity) {
                    $left = $available[$sku] - $quantity;
                    $this->database->query('UPDATE products SET available = ? WHERE sku = ?', [$left, (string) $sku]);
                    $this->queue->enqueue((string) $sku, $left, $order->channel);
                }
            }

            return ['status' => $status, 'duplicate' => false];
        });
    }

    /**
     * One query per SKU, so the lock order is the order of $skus and not a choice of
     * the query planner. Two orders for A+B and B+A therefore queue up behind each other.
     *
     * @param list<string> $skus
     * @return array<array-key, int|null> null for a SKU that does not exist
     */
    private function lockProducts(array $skus): array
    {
        $available = [];
        foreach ($skus as $sku) {
            $row = $this->database
                ->query('SELECT available FROM products WHERE sku = ? FOR UPDATE', [$sku])
                ->fetch_assoc();
            $available[$sku] = $row['available'] ?? null;
        }

        return $available;
    }

    /**
     * @param array<array-key, int> $wanted
     * @param array<array-key, int|null> $available
     */
    private static function decide(array $wanted, array $available): OrderStatus
    {
        if (in_array(null, $available, true)) {
            return OrderStatus::UnknownSku;
        }
        foreach ($wanted as $sku => $quantity) {
            if ($available[$sku] < $quantity) {
                return OrderStatus::OutOfStock;
            }
        }

        return OrderStatus::Reserved;
    }

    /** Returns false if this marketplace order is already recorded. */
    private function recordOrder(Order $order, OrderStatus $status): bool
    {
        try {
            // The unique key decides, not a SELECT before it: two deliveries of the same
            // order can both find nothing and both continue.
            $orderId = $this->database->query(
                'INSERT INTO orders (channel, external_id, status) VALUES (?, ?, ?) RETURNING id',
                [$order->channel, $order->externalId, $status->value],
            )->fetch_column();
        } catch (mysqli_sql_exception $error) {
            if ($error->getCode() === self::DUPLICATE_KEY) {
                return false;
            }
            throw $error;
        }

        foreach ($order->lines as $index => $line) {
            $this->database->query(
                'INSERT INTO order_lines (order_id, line_no, sku, quantity) VALUES (?, ?, ?, ?)',
                [$orderId, $index + 1, $line['sku'], $line['quantity']],
            );
        }

        return true;
    }

    private function recordedStatus(Order $order): OrderStatus
    {
        return OrderStatus::from($this->database->query(
            'SELECT status FROM orders WHERE channel = ? AND external_id = ?',
            [$order->channel, $order->externalId],
        )->fetch_column());
    }
}
