<?php

declare(strict_types=1);

namespace MarketplaceStock;

/**
 * Quantities waiting to be sent to the sales channels.
 *
 * next_attempt_at is the only clock: it is the due time of a waiting row, the end of the
 * back-off after an error and, while a worker is sending, the end of that worker's lease.
 */
final class ChannelQueue
{
    public const array CHANNELS = ['shopify', 'ebay', 'amazon'];
    public const int MAX_ATTEMPTS = 5;
    public const int FIRST_RETRY_SECONDS = 30;
    public const int LEASE_SECONDS = 120;

    /**
     * Assignments run from left to right, so status has to change last. A row that is
     * still pending keeps its due time: it may be leased to a worker or backing off.
     */
    private const string NEW_QUANTITY = "quantity = ?, version = version + 1, attempts = 0,
        next_attempt_at = IF(status = 'pending', next_attempt_at, NOW(6)), status = 'pending'";

    public function __construct(private readonly Database $database)
    {
    }

    /** Call inside the transaction that changes the stock, with the product row locked. */
    public function enqueue(string $sku, int $quantity, string $soldOn): void
    {
        foreach (array_diff(self::CHANNELS, [$soldOn]) as $channel) {
            $this->database->query(
                'INSERT INTO channel_updates (channel, sku, quantity, next_attempt_at) VALUES (?, ?, ?, NOW(6))
                 ON DUPLICATE KEY UPDATE ' . self::NEW_QUANTITY,
                [$channel, $sku, $quantity, $quantity],
            );
        }
        // The selling channel lowered its own number already. But if an older quantity is
        // still on its way there, that one would undo it, so it has to be replaced too.
        $this->database->query(
            'UPDATE channel_updates SET ' . self::NEW_QUANTITY . "
             WHERE channel = ? AND sku = ? AND status <> 'sent'",
            [$quantity, $soldOn, $sku],
        );
    }

    /** Leases one due row. The row lock is gone when this returns; the lease is not. */
    public function claim(): ?ChannelUpdate
    {
        return $this->database->transaction(function (): ?ChannelUpdate {
            $row = $this->database->query(
                "SELECT channel, sku, quantity, version FROM channel_updates
                 WHERE status = 'pending' AND next_attempt_at <= NOW(6)
                 ORDER BY next_attempt_at LIMIT 1 FOR UPDATE SKIP LOCKED"
            )->fetch_assoc();
            if ($row === null) {
                return null;
            }
            $update = new ChannelUpdate(...$row, claimToken: bin2hex(random_bytes(16)));
            $this->database->query(
                'UPDATE channel_updates SET claim_token = ?, next_attempt_at = NOW(6) + INTERVAL ? SECOND
                 WHERE channel = ? AND sku = ?',
                [$update->claimToken, self::LEASE_SECONDS, $update->channel, $update->sku],
            );

            return $update;
        });
    }

    /** If the quantity changed during the call, the row stays pending and is due at once. */
    public function markSent(ChannelUpdate $update): void
    {
        $this->finish(
            $update,
            "status = IF(version = ?, 'sent', 'pending'), attempts = 0, last_error = NULL, next_attempt_at = NOW(6)",
            [$update->version],
        );
    }

    /** The limit and the delay use attempts as already raised by the first assignment. */
    public function markFailed(ChannelUpdate $update, string $reason): void
    {
        $this->finish(
            $update,
            "attempts = attempts + 1, status = IF(attempts >= ?, 'failed', 'pending'), last_error = ?,
             next_attempt_at = NOW(6) + INTERVAL ? * POW(2, attempts - 1) SECOND",
            [self::MAX_ATTEMPTS, mb_strcut(mb_scrub($reason, 'UTF-8'), 0, 500, 'UTF-8'), self::FIRST_RETRY_SECONDS],
        );
    }

    /**
     * The token keeps a worker that outlived its lease from overwriting the result of the
     * worker that took over.
     *
     * @param list<string|int> $params
     */
    private function finish(ChannelUpdate $update, string $assignments, array $params): void
    {
        $this->database->transaction(fn () => $this->database->query(
            "UPDATE channel_updates SET $assignments, claim_token = NULL
             WHERE channel = ? AND sku = ? AND claim_token = ?",
            [...$params, $update->channel, $update->sku, $update->claimToken],
        ));
    }
}
