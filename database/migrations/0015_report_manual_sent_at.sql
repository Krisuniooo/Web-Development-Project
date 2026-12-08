-- Separates manual "Send test summary now" cooldowns from scheduled weekly cron deliveries
-- so sending a test summary mid-week never skips the next Monday's scheduled report.
ALTER TABLE servers
    ADD COLUMN report_manual_sent_at TIMESTAMPTZ;
