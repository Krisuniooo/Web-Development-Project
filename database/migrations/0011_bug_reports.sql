-- Bug reports submitted from the panel for a managed server, storing only a relative path to an optional uploaded screenshot.
CREATE TABLE bug_reports (
    id BIGSERIAL PRIMARY KEY,
    server_id BIGINT NOT NULL REFERENCES servers(id) ON DELETE CASCADE,
    reporter_platform_id TEXT NOT NULL,
    reporter_name TEXT NOT NULL,
    title TEXT NOT NULL CHECK (char_length(title) BETWEEN 3 AND 120),
    description TEXT NOT NULL CHECK (char_length(description) BETWEEN 10 AND 2000),
    screenshot_path TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX idx_bug_reports_server_created ON bug_reports (server_id, created_at DESC, id DESC);
