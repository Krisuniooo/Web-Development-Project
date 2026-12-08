-- Enforce lowercase-unique admin usernames and snapshot moderation language on moderation_events
-- so historical wrong-decision reviews keep the language used at decision time.
UPDATE admin_users SET username = LOWER(username);

ALTER TABLE admin_users
    ADD CONSTRAINT admin_users_username_lower CHECK (username = LOWER(username));

ALTER TABLE moderation_events
    ADD COLUMN language chat_language;

UPDATE moderation_events e
SET language = c.language
FROM channels c
WHERE c.id = e.channel_id AND e.language IS NULL;

CREATE OR REPLACE VIEW wrong_decision_events AS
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
