<?php

declare(strict_types=1);

namespace MarketplaceStock;

use JsonException;

final class ShopifyWebhook
{
    /** Must get the body exactly as received: re-encoded JSON has another signature. */
    public static function hasValidSignature(string $rawBody, string $signature, string $secret): bool
    {
        return hash_equals(base64_encode(hash_hmac('sha256', $rawBody, $secret, true)), $signature);
    }

    public static function parseOrder(string $rawBody): Order
    {
        try {
            $payload = json_decode($rawBody, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $error) {
            throw new InvalidPayload('Body is not valid JSON', previous: $error);
        }

        $id = $payload['id'] ?? null;
        $items = $payload['line_items'] ?? null;
        if ((!is_int($id) && !is_string($id)) || $id === '' || !is_array($items) || $items === []) {
            throw new InvalidPayload('Order needs an id and at least one line item');
        }

        return new Order('shopify', (string) $id, array_map(self::parseLine(...), array_values($items)));
    }

    /** @return array{sku: string, quantity: int} */
    private static function parseLine(mixed $item): array
    {
        if (!is_array($item) || !array_key_exists('sku', $item) || !is_int($item['quantity'] ?? null)) {
            throw new InvalidPayload('Every line item needs a sku and an integer quantity');
        }
        // A product without a SKU is a valid order we cannot match to stock. It is
        // stored with an empty SKU and ends up as unknown_sku instead of being refused.
        $sku = $item['sku'] ?? '';
        if (!is_string($sku) || $item['quantity'] < 1) {
            throw new InvalidPayload('Line item has an invalid sku or quantity');
        }

        return ['sku' => $sku, 'quantity' => $item['quantity']];
    }
}
