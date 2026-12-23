<?php

declare(strict_types=1);

namespace MarketplaceStock;

use Closure;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use RuntimeException;
use Throwable;

final class Database
{
    private const int LOCK_WAIT_TIMEOUT = 1205;
    private const int DEADLOCK = 1213;
    public const int MAX_ATTEMPTS = 3;

    private function __construct(private readonly mysqli $connection)
    {
    }

    public static function fromEnvironment(): self
    {
        $env = static fn (string $name): ?string => getenv($name) === false ? null : getenv($name);
        $name = $env('DB_NAME');
        $user = $env('DB_USER');
        if ($name === null || $user === null || ($env('DB_HOST') ?? $env('DB_SOCKET')) === null) {
            throw new RuntimeException('Set DB_NAME, DB_USER and either DB_HOST or DB_SOCKET');
        }

        $connection = new mysqli(
            $env('DB_HOST') ?? 'localhost',
            $user,
            $env('DB_PASSWORD') ?? '',
            $name,
            (int) ($env('DB_PORT') ?? 3306),
            $env('DB_SOCKET'),
        );
        $connection->set_charset('utf8mb4');

        $database = new self($connection);
        // Every decision is made on rows locked with FOR UPDATE, so the gap locks of
        // REPEATABLE READ would only add deadlocks. The one-second timeout applies to each
        // lock wait. Several product locks can push the total past Shopify's five-second deadline.
        $database->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $database->query(
            "SET SESSION sql_mode = 'TRADITIONAL', time_zone = '+00:00', innodb_lock_wait_timeout = 1"
        );

        return $database;
    }

    /** @param list<string|int|null> $params */
    public function query(string $sql, array $params = []): mysqli_result|bool
    {
        return $this->connection->execute_query($sql, $params);
    }

    /**
     * Runs $work in a transaction and starts it over after a deadlock or lock timeout.
     * $work can run more than once, so it must not have effects outside the database.
     */
    public function transaction(Closure $work): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->connection->begin_transaction();
                $result = $work();
                $this->connection->commit();

                return $result;
            } catch (Throwable $error) {
                $this->rollBack();
                $retryable = $error instanceof mysqli_sql_exception
                    && in_array($error->getCode(), [self::LOCK_WAIT_TIMEOUT, self::DEADLOCK], true);
                if (!$retryable || $attempt === self::MAX_ATTEMPTS) {
                    throw $error;
                }
                usleep(random_int(5_000, 25_000) * $attempt);
            }
        }
    }

    private function rollBack(): void
    {
        try {
            $this->connection->rollback();
        } catch (mysqli_sql_exception $error) {
            // Usually a lost connection. Log it, so the caller sees the original error.
            error_log('Rollback failed: ' . $error->getMessage());
        }
    }
}
