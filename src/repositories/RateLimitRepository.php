<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;
use Throwable;

/**
 * PostgreSQL-backed sliding-window rate limiter shared across all PHP-FPM workers and sessions,
 * so dropping cookies or opening parallel browser contexts cannot bypass throttles.
 */
final class RateLimitRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** Returns true when $bucket has already accumulated at least $maxHits within the last $windowSeconds. */
    public function isLimited(string $bucket, int $maxHits, int $windowSeconds): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM rate_limits
             WHERE bucket = :bucket
               AND hit_at > now() - make_interval(secs => :window)',
        );
        $statement->bindValue('bucket', $bucket);
        $statement->bindValue('window', max(1, $windowSeconds), PDO::PARAM_INT);
        $statement->execute();

        return (int) $statement->fetchColumn() >= max(1, $maxHits);
    }

    /** Records one hit in $bucket and prunes expired hits for that bucket. */
    public function recordHit(string $bucket, int $windowSeconds): void
    {
        $window = max(1, $windowSeconds);
        $prune = $this->pdo->prepare(
            'DELETE FROM rate_limits
             WHERE bucket = :bucket
               AND hit_at <= now() - make_interval(secs => :window)',
        );
        $prune->bindValue('bucket', $bucket);
        $prune->bindValue('window', $window, PDO::PARAM_INT);
        $prune->execute();

        $insert = $this->pdo->prepare('INSERT INTO rate_limits (bucket, hit_at) VALUES (:bucket, now())');
        $insert->execute(['bucket' => $bucket]);
    }

    /** Clears recorded hits for a bucket (for example, per-username failures after a valid admin sign-in). */
    public function clearBucket(string $bucket): void
    {
        $statement = $this->pdo->prepare('DELETE FROM rate_limits WHERE bucket = :bucket');
        $statement->execute(['bucket' => $bucket]);
    }

    /**
     * Atomically checks and consumes one quota slot for $bucket using a per-bucket transaction advisory lock.
     * Returns null when allowed, or the number of seconds until the oldest hit expires when rate-limited.
     */
    public function consume(string $bucket, int $maxHits, int $windowSeconds): ?int
    {
        $limit = max(1, $maxHits);
        $window = max(1, $windowSeconds);

        $this->pdo->beginTransaction();

        try {
            $lock = $this->pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(:bucket, 0))');
            $lock->execute(['bucket' => $bucket]);

            $prune = $this->pdo->prepare(
                'DELETE FROM rate_limits
                 WHERE bucket = :bucket
                   AND hit_at <= now() - make_interval(secs => :window)',
            );
            $prune->bindValue('bucket', $bucket);
            $prune->bindValue('window', $window, PDO::PARAM_INT);
            $prune->execute();

            $stats = $this->pdo->prepare(
                'SELECT COUNT(*) AS hits,
                        CEIL(EXTRACT(EPOCH FROM (MIN(hit_at) + make_interval(secs => :window) - now()))) AS wait_seconds
                 FROM rate_limits
                 WHERE bucket = :bucket',
            );
            $stats->bindValue('bucket', $bucket);
            $stats->bindValue('window', $window, PDO::PARAM_INT);
            $stats->execute();
            $row = $stats->fetch(PDO::FETCH_ASSOC);
            $hits = is_array($row) ? (int) ($row['hits'] ?? 0) : 0;

            if ($hits >= $limit) {
                $this->pdo->commit();

                return max(1, (int) ($row['wait_seconds'] ?? $window));
            }

            $insert = $this->pdo->prepare('INSERT INTO rate_limits (bucket, hit_at) VALUES (:bucket, now())');
            $insert->execute(['bucket' => $bucket]);

            $this->pdo->commit();

            return null;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }

    /** Removes stale rate-limit records older than $seconds (called by bin/cleanup.php). */
    public function pruneOlderThan(int $seconds = 86400): int
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM rate_limits
             WHERE hit_at < now() - make_interval(secs => :seconds)',
        );
        $statement->bindValue('seconds', max(60, $seconds), PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount();
    }
}
