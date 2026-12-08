<?php

declare(strict_types=1);

namespace App;

/**
 * Small per-UID atomic file cache with flock() stampede protection for public health probes (/status, /app).
 * Uses a private 0700 directory keyed by effective UID so CLI/root runs can never lock out www-data in sticky /tmp,
 * refuses symlinks, and serializes concurrent cache misses so a down service cannot saturate PHP-FPM workers.
 */
final class HealthCache
{
    /** @param callable(): bool $probe */
    public static function remember(
        string $namespace,
        string $key,
        int $ttlSeconds,
        callable $probe,
        ?string $cacheDir = null,
        ?int $now = null,
    ): bool {
        $ttl = max(1, $ttlSeconds);
        $time = $now ?? time();
        $dir = self::resolveDirectory($cacheDir);

        if ($dir === null) {
            return (bool) $probe();
        }

        $safeNamespace = preg_replace('/[^a-z0-9_-]/i', '_', $namespace) ?: 'health';
        $path = $dir . DIRECTORY_SEPARATOR . $safeNamespace . '-' . hash('sha256', $key) . '.json';

        $cached = self::readFresh($path, $time, $ttl);

        if ($cached !== null) {
            return $cached;
        }

        $lockPath = $path . '.lock';
        $lock = !is_link($lockPath) ? @fopen($lockPath, 'c') : false;

        if (is_resource($lock)) {
            @chmod($lockPath, 0600);
            @flock($lock, LOCK_EX);
        }

        try {
            // Re-check inside lock so concurrent cache-miss requests reuse the single probe result
            $cached = self::readFresh($path, $time, $ttl);

            if ($cached !== null) {
                return $cached;
            }

            $ok = (bool) $probe();
            $payload = json_encode(['checkedAt' => $time, 'ok' => $ok]);

            if (is_string($payload)) {
                $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';

                if (@file_put_contents($tmp, $payload, LOCK_EX) !== false) {
                    @chmod($tmp, 0600);

                    if (!@rename($tmp, $path)) {
                        @unlink($tmp);
                    }
                }
            }

            return $ok;
        } finally {
            if (is_resource($lock)) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    private static function readFresh(string $path, int $time, int $ttl): ?bool
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (
            is_array($decoded)
            && is_int($decoded['checkedAt'] ?? null)
            && is_bool($decoded['ok'] ?? null)
            && ($time - $decoded['checkedAt']) >= 0
            && ($time - $decoded['checkedAt']) < $ttl
        ) {
            return $decoded['ok'];
        }

        return null;
    }

    private static function resolveDirectory(?string $cacheDir): ?string
    {
        $isCustom = $cacheDir !== null && trim($cacheDir) !== '';

        if ($isCustom) {
            $dir = rtrim($cacheDir, '/\\');
        } else {
            $owner = function_exists('posix_geteuid')
                ? (string) posix_geteuid()
                : (preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) get_current_user()) ?: 'default');
            $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'chatwarden-health-' . $owner;
        }

        if (is_link($dir)) {
            return null;
        }

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }

        if (is_link($dir) || !is_writable($dir)) {
            return null;
        }

        if (!$isCustom && function_exists('posix_geteuid') && @fileowner($dir) !== posix_geteuid()) {
            return null;
        }

        return $dir;
    }
}
