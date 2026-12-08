-- Weekly report email ownership verification (SHA-256 token hash, 24h expiry, DB-backed cooldown).
ALTER TABLE servers
    ADD COLUMN report_email_verified_at TIMESTAMPTZ,
    ADD COLUMN report_verify_token_hash TEXT,
    ADD COLUMN report_verify_sent_at TIMESTAMPTZ,
    ADD COLUMN report_verify_expires_at TIMESTAMPTZ;

CREATE INDEX idx_servers_report_verify_token_hash
    ON servers (report_verify_token_hash)
    WHERE report_verify_token_hash IS NOT NULL;
