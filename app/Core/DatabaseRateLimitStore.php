<?php

declare(strict_types=1);

namespace App\Core;

use App\Database\Connection;
use Throwable;

/**
 * Rate-limit counters kept in MySQL, for hosts with no Redis.
 *
 * Counts must outlive the request, or a limiter is a decoration: the in-process
 * ArrayRateLimitStore starts at zero on every request under PHP-FPM, so a
 * "20 per 5 minutes" login throttle allows any number. This store is what makes
 * the throttles real on shared hosting.
 *
 * If the table is missing (migrations not yet run) it falls back to the
 * in-process store rather than taking the site down, which is the behaviour the
 * app had before this store existed.
 */
final class DatabaseRateLimitStore implements RateLimitStore
{
    private const TABLE = 'rate_limits';

    private ?ArrayRateLimitStore $fallback = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly Clock $clock,
    ) {
    }

    public function increment(string $key, int $decaySeconds): int
    {
        if ($this->fallback !== null) {
            return $this->fallback->increment($key, $decaySeconds);
        }

        $hash    = $this->hash($key);
        $now     = $this->clock->timestamp();
        $expires = $now + max(1, $decaySeconds);

        try {
            // Reset an expired window in the same statement that counts the hit,
            // so two requests racing at the boundary cannot both see "expired".
            $updated = $this->connection->statement(
                'UPDATE ' . self::TABLE . '
                 SET hits = CASE WHEN expires_at <= ? THEN 1 ELSE hits + 1 END,
                     expires_at = CASE WHEN expires_at <= ? THEN ? ELSE expires_at END
                 WHERE key_hash = ?',
                [$now, $now, $expires, $hash]
            )->rowCount();

            if ($updated === 0) {
                try {
                    $this->connection->statement(
                        'INSERT INTO ' . self::TABLE . ' (key_hash, hits, expires_at) VALUES (?, 1, ?)',
                        [$hash, $expires]
                    );

                    $this->collectGarbage($now);

                    return 1;
                } catch (Throwable) {
                    // Another request inserted the row first: count against it.
                    $this->connection->statement(
                        'UPDATE ' . self::TABLE . ' SET hits = hits + 1 WHERE key_hash = ?',
                        [$hash]
                    );
                }
            }

            return $this->get($key);
        } catch (Throwable) {
            return $this->fallback()->increment($key, $decaySeconds);
        }
    }

    public function get(string $key): int
    {
        if ($this->fallback !== null) {
            return $this->fallback->get($key);
        }

        try {
            $value = $this->connection->scalar(
                'SELECT hits FROM ' . self::TABLE . ' WHERE key_hash = ? AND expires_at > ?',
                [$this->hash($key), $this->clock->timestamp()]
            );

            return (int) ($value ?? 0);
        } catch (Throwable) {
            return $this->fallback()->get($key);
        }
    }

    public function forget(string $key): void
    {
        if ($this->fallback !== null) {
            $this->fallback->forget($key);

            return;
        }

        try {
            $this->connection->statement('DELETE FROM ' . self::TABLE . ' WHERE key_hash = ?', [$this->hash($key)]);
        } catch (Throwable) {
            $this->fallback()->forget($key);
        }
    }

    public function ttl(string $key): int
    {
        if ($this->fallback !== null) {
            return $this->fallback->ttl($key);
        }

        try {
            $expires = $this->connection->scalar(
                'SELECT expires_at FROM ' . self::TABLE . ' WHERE key_hash = ?',
                [$this->hash($key)]
            );

            return $expires === null ? 0 : max(0, (int) $expires - $this->clock->timestamp());
        } catch (Throwable) {
            return $this->fallback()->ttl($key);
        }
    }

    private function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    /** Expired rows are cleared now and then, never on every request. */
    private function collectGarbage(int $now): void
    {
        if (random_int(1, 100) !== 1) {
            return;
        }

        try {
            $this->connection->statement('DELETE FROM ' . self::TABLE . ' WHERE expires_at <= ?', [$now]);
        } catch (Throwable) {
            // Housekeeping only.
        }
    }

    private function fallback(): ArrayRateLimitStore
    {
        return $this->fallback ??= new ArrayRateLimitStore($this->clock);
    }
}
