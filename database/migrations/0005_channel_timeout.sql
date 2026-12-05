-- how long the bot times out an author on a channel when a rule's action is "timeout", in seconds (1 min to 24 h);
-- defaults to 10 minutes, matching Twitch's standard timeout and well within Discord's 28-day and Twitch's 14-day limits
ALTER TABLE channels
    ADD COLUMN timeout_seconds INTEGER NOT NULL DEFAULT 600 CHECK (timeout_seconds BETWEEN 60 AND 86400);
