-- whether a moderator marked a bot decision as a false positive ("wrong decision"), and when;
-- survives bin/cleanup.php content stripping after 30 days, and overturned events stop counting toward repeat-offender escalation
ALTER TABLE moderation_events
    ADD COLUMN is_wrong BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN marked_wrong_at TIMESTAMPTZ;

CREATE INDEX moderation_events_is_wrong_idx
    ON moderation_events (id DESC)
    WHERE is_wrong;
