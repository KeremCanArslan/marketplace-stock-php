<?php

declare(strict_types=1);

use MarketplaceStock\Database;

/**
 * The mistake this repository is about: read the stock, decide, write it back, no lock.
 * Only the control test uses it. If it does not oversell, the parallel test proves nothing.
 */
final class NaiveReservation
{
    public static function place(Database $database, string $sku, int $quantity): string
    {
        $available = available($database, $sku);
        if ($available < $quantity) {
            return 'out_of_stock';
        }
        $database->query('UPDATE products SET available = ? WHERE sku = ?', [$available - $quantity, $sku]);

        return 'reserved';
    }
}
