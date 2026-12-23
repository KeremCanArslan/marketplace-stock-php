-- SKUs and external ids are compared byte for byte: with a default collation
-- 'ab-1' would match 'AB-1' and lock or sell the wrong product.

CREATE TABLE products (
    sku       VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
    available INT NOT NULL,
    PRIMARY KEY (sku),
    CONSTRAINT products_never_oversold CHECK (available >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE orders (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    channel     VARCHAR(20) NOT NULL,
    external_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
    status      VARCHAR(20) NOT NULL,
    created_at  DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY one_row_per_marketplace_order (channel, external_id),
    CONSTRAINT orders_channel CHECK (channel IN ('shopify', 'ebay', 'amazon')),
    CONSTRAINT orders_status CHECK (status IN ('reserved', 'out_of_stock', 'unknown_sku'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- No foreign key on sku: an order for an unknown SKU must still be recorded.
CREATE TABLE order_lines (
    order_id BIGINT UNSIGNED NOT NULL,
    line_no  SMALLINT UNSIGNED NOT NULL,
    sku      VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
    quantity INT NOT NULL,
    PRIMARY KEY (order_id, line_no),
    CONSTRAINT order_lines_order FOREIGN KEY (order_id) REFERENCES orders (id),
    CONSTRAINT order_lines_quantity CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One row per channel and product. It holds the latest quantity, not a history.
CREATE TABLE channel_updates (
    channel         VARCHAR(20) NOT NULL,
    sku             VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
    quantity        INT NOT NULL,
    version         INT UNSIGNED NOT NULL DEFAULT 1,
    status          VARCHAR(10) NOT NULL DEFAULT 'pending',
    attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME(6) NOT NULL,
    claim_token     CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    last_error      VARCHAR(500) NULL,
    PRIMARY KEY (channel, sku),
    KEY due (status, next_attempt_at),
    CONSTRAINT channel_updates_product FOREIGN KEY (sku) REFERENCES products (sku),
    CONSTRAINT channel_updates_channel CHECK (channel IN ('shopify', 'ebay', 'amazon')),
    CONSTRAINT channel_updates_status CHECK (status IN ('pending', 'sent', 'failed')),
    CONSTRAINT channel_updates_quantity CHECK (quantity >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
