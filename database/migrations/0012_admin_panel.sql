-- Standalone application administrator accounts (independent of Discord/Twitch OAuth),
-- bug-report resolution status, and two SQL views powering the /admin review console.
CREATE TYPE bug_report_status AS ENUM ('open', 'resolved');

CREATE TABLE admin_users (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    username TEXT NOT NULL UNIQUE CHECK (char_length(username) BETWEEN 3 AND 64),
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'admin' CHECK (role IN ('admin')),
    last_login_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TRIGGER admin_users_set_updated_at BEFORE UPDATE ON admin_users
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

ALTER TABLE bug_reports
    ADD COLUMN status bug_report_status NOT NULL DEFAULT 'open',
    ADD COLUMN updated_at TIMESTAMPTZ NOT NULL DEFAULT now();

CREATE TRIGGER bug_reports_set_updated_at BEFORE UPDATE ON bug_reports
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

CREATE INDEX idx_bug_reports_status_created ON bug_reports (status, created_at DESC, id DESC);

-- Bug reports joined with owning server metadata for the /admin bug inbox.
CREATE VIEW bug_report_overview AS
SELECT
    b.id,
    b.server_id,
    s.platform,
    s.platform_server_id,
    s.name AS server_name,
    b.reporter_platform_id,
    b.reporter_name,
    b.title,
    b.description,
    b.screenshot_path,
    b.status,
    b.created_at,
    b.updated_at
FROM bug_reports b
JOIN servers s ON s.id = b.server_id;

-- Moderation events marked by server moderators as wrong decisions, joined with server and channel context.
CREATE VIEW wrong_decision_events AS
SELECT
    e.id,
    s.platform,
    s.name AS server_name,
    e.channel_name,
    c.language,
    e.category,
    e.level,
    e.model,
    e.action,
    e.content,
    e.score,
    e.author_name,
    e.created_at,
    e.marked_wrong_at
FROM moderation_events e
JOIN channels c ON c.id = e.channel_id
JOIN servers s ON s.id = c.server_id
WHERE e.is_wrong = TRUE;
