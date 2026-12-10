-- Removes what nothing reads: the 'ban' action the bot never takes, columns that were written but never shown,
-- and an index that 0017's moderation_events_wrong_marked_idx replaced.
-- Both views use the changed tables, so they are dropped first and made again at the end.
DROP VIEW bug_report_overview;
DROP VIEW wrong_decision_events;

-- PostgreSQL cannot drop one value of an enum, so the type is made again without 'ban';
-- the cast fails, and the whole migration with it, if any row still holds 'ban'
ALTER TYPE moderation_action RENAME TO moderation_action_old;
CREATE TYPE moderation_action AS ENUM ('flag', 'delete', 'timeout');

ALTER TABLE channel_rules
    ALTER COLUMN action TYPE moderation_action USING action::text::moderation_action;
ALTER TABLE moderation_events
    ALTER COLUMN action TYPE moderation_action USING action::text::moderation_action;

DROP TYPE moderation_action_old;

ALTER TABLE moderation_events DROP COLUMN platform_message_id;
ALTER TABLE bug_reports DROP COLUMN reporter_platform_id;
-- the /admin console has one kind of account, so a role column could only ever hold 'admin'
ALTER TABLE admin_users
    DROP COLUMN role,
    DROP COLUMN last_login_at;

DROP INDEX moderation_events_is_wrong_idx;

-- Bug reports joined with owning server metadata for the /admin bug inbox.
CREATE VIEW bug_report_overview AS
SELECT
    b.id,
    s.platform,
    s.name AS server_name,
    b.reporter_name,
    b.title,
    b.description,
    b.screenshot_path,
    b.status,
    b.created_at
FROM bug_reports b
JOIN servers s ON s.id = b.server_id;

-- Moderation events marked by server moderators as wrong decisions, joined with server and channel context.
CREATE VIEW wrong_decision_events AS
SELECT
    e.id,
    s.platform,
    s.name AS server_name,
    e.channel_name,
    COALESCE(e.language, c.language) AS language,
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
