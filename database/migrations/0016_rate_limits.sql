-- Database-backed sliding-window rate limits for sensitive endpoints (/admin/login, /app/check-message),
-- so dropping session cookies or using parallel browser sessions cannot bypass throttling.
CREATE TABLE rate_limits (
    bucket TEXT NOT NULL,
    hit_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX idx_rate_limits_bucket_hit_at ON rate_limits (bucket, hit_at DESC);
CREATE INDEX idx_rate_limits_hit_at ON rate_limits (hit_at);
