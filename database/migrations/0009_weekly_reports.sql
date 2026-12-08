-- optional weekly server-stats email digest settings per server (NULL report_email means disabled)
ALTER TABLE servers
    ADD COLUMN report_email TEXT,
    ADD COLUMN report_language chat_language NOT NULL DEFAULT 'en',
    ADD COLUMN report_sent_at TIMESTAMPTZ,
    ADD CONSTRAINT servers_report_email_non_empty CHECK (report_email IS NULL OR length(trim(report_email)) > 0);
