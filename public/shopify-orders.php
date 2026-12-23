<?php

declare(strict_types=1);

// Endpoint for the Shopify orders/create webhook.

require __DIR__ . '/../src/bootstrap.php';

use MarketplaceStock\ChannelQueue;
use MarketplaceStock\Database;
use MarketplaceStock\InvalidPayload;
use MarketplaceStock\ShopifyWebhook;
use MarketplaceStock\StockReservation;

ini_set('display_errors', '0');

function respond(int $code, array $body): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['error' => 'Method not allowed']);
}

$secret = getenv('SHOPIFY_WEBHOOK_SECRET');
if ($secret === false || $secret === '') {
    error_log('SHOPIFY_WEBHOOK_SECRET is not set');
    respond(500, ['error' => 'Internal error']);
}

$rawBody = file_get_contents('php://input');
if (!ShopifyWebhook::hasValidSignature($rawBody, $_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] ?? '', $secret)) {
    respond(401, ['error' => 'Invalid signature']);
}

try {
    $order = ShopifyWebhook::parseOrder($rawBody);
    $database = Database::fromEnvironment();
    $result = (new StockReservation($database, new ChannelQueue($database)))->place($order);
} catch (InvalidPayload $error) {
    error_log('Rejected Shopify order: ' . $error->getMessage());
    respond(400, ['error' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log((string) $error);
    respond(500, ['error' => 'Internal error']);
}

// An order that cannot be reserved is still a 200: it is recorded, and sending the same
// webhook again would not change the outcome.
respond(200, $result);
