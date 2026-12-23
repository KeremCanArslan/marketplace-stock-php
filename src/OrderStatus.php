<?php

declare(strict_types=1);

namespace MarketplaceStock;

enum OrderStatus: string
{
    case Reserved = 'reserved';
    case OutOfStock = 'out_of_stock';
    case UnknownSku = 'unknown_sku';
}
