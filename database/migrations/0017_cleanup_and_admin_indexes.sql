-- Partial and supporting indexes for daily cleanup retention queries and /admin review lists.
CREATE INDEX moderation_events_unstripped_created_at_idx
    ON moderation_events (created_at)
    WHERE content IS NOT NULL OR author_platform_id IS NOT NULL OR author_name IS NOT NULL;

CREATE INDEX idx_bug_reports_created_at
    ON bug_reports (created_at);

CREATE INDEX moderation_events_wrong_marked_idx
    ON moderation_events (marked_wrong_at DESC NULLS LAST, id DESC)
    WHERE is_wrong;

CREATE INDEX idx_servers_removed_updated_at
    ON servers (updated_at)
    WHERE status = 'removed';

CREATE INDEX idx_servers_unverified_report_expires
    ON servers (report_verify_expires_at)
    WHERE status = 'active' AND report_email_verified_at IS NULL AND report_verify_expires_at IS NOT NULL;
