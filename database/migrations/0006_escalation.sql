-- per-channel repeat-offender escalation: after N deleted/timed-out offences within a rolling window,
-- a "delete" action automatically escalates to "timeout" (0 disables escalation)
ALTER TABLE channels
    ADD COLUMN escalation_after SMALLINT NOT NULL DEFAULT 0 CHECK (escalation_after IN (0, 2, 3, 5)),
    ADD COLUMN escalation_window_minutes INTEGER NOT NULL DEFAULT 60 CHECK (escalation_window_minutes BETWEEN 10 AND 10080);

-- fast per-author recent offence count inside a channel's rolling window
CREATE INDEX moderation_events_channel_author_created_at_idx
    ON moderation_events (channel_id, author_platform_id, created_at DESC)
    WHERE author_platform_id IS NOT NULL;
