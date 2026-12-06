-- composite indexes matching ModerationEventRepository::findForServer() pagination and filter queries on /app/logs
CREATE INDEX moderation_events_channel_id_id_idx
    ON moderation_events (channel_id, id DESC);

CREATE INDEX moderation_events_channel_platform_id_idx
    ON moderation_events (channel_id, platform_channel_id, id DESC);

CREATE INDEX moderation_events_channel_category_id_idx
    ON moderation_events (channel_id, category, id DESC);

CREATE INDEX moderation_events_channel_action_id_idx
    ON moderation_events (channel_id, action, id DESC);

CREATE INDEX moderation_events_channel_wrong_id_idx
    ON moderation_events (channel_id, id DESC)
    WHERE is_wrong;
