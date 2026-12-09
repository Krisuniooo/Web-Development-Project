<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class ServerRepository implements ReportSettingsStore
{
    // how long the channels, rules and events of a server are kept after the bot left it, in case it comes back;
    // bin/cleanup.php deletes them after that
    public const KEEP_REMOVED_DAYS = 30;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * The servers from the list that have the bot on them.
     *
     * @param list<string> $platformServerIds
     * @return list<string>
     */
    public function findActiveIds(string $platform, array $platformServerIds): array
    {
        $statement = $this->pdo->prepare(
            "SELECT platform_server_id FROM servers
             WHERE platform = :platform AND status = 'active' AND platform_server_id = ANY (CAST(:ids AS TEXT[]))",
        );
        $statement->execute([
            'platform' => $platform,
            'ids' => self::textArray($platformServerIds),
        ]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Adds the server as active, or brings it back and updates its name if it was there before. */
    public function saveActive(string $platform, string $platformServerId, string $name): void
    {
        // a row that would not change is skipped, so updated_at keeps the time of the last real change
        $statement = $this->pdo->prepare(
            "INSERT INTO servers (platform, platform_server_id, name)
             VALUES (:platform, :platform_server_id, :name)
             ON CONFLICT (platform, platform_server_id) DO UPDATE SET name = EXCLUDED.name, status = 'active'
             WHERE servers.name <> EXCLUDED.name OR servers.status <> 'active'",
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
            'name' => $name,
        ]);
    }

    public function markRemoved(string $platform, string $platformServerId): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE servers
             SET status = 'removed',
                 report_email = CASE WHEN report_email_verified_at IS NULL THEN NULL ELSE report_email END,
                 report_verify_token_hash = NULL,
                 report_verify_expires_at = NULL
             WHERE platform = :platform AND platform_server_id = :platform_server_id AND status = 'active'",
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);
    }

    /**
     * Marks every active server that is not on the list as removed.
     *
     * @param list<string> $platformServerIds
     */
    public function markRemovedExcept(string $platform, array $platformServerIds): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE servers
             SET status = 'removed',
                 report_email = CASE WHEN report_email_verified_at IS NULL THEN NULL ELSE report_email END,
                 report_verify_token_hash = NULL,
                 report_verify_expires_at = NULL
             WHERE platform = :platform AND status = 'active' AND platform_server_id <> ALL (CAST(:kept AS TEXT[]))",
        );
        $statement->execute([
            'platform' => $platform,
            'kept' => self::textArray($platformServerIds),
        ]);
    }

    /**
     * Writes on which of the platform's active servers the bot is a moderator, for the panel. Only the rows that change,
     * so updated_at keeps the time of the last real change.
     *
     * @param list<string> $moderatedIds
     */
    public function saveBotModerator(string $platform, array $moderatedIds): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE servers SET bot_is_moderator = checked.is_moderator
             FROM (
                 SELECT id, platform_server_id = ANY (CAST(:ids AS TEXT[])) AS is_moderator
                 FROM servers WHERE platform = :platform AND status = 'active'
             ) AS checked
             WHERE servers.id = checked.id AND servers.bot_is_moderator IS DISTINCT FROM checked.is_moderator",
        );
        $statement->execute([
            'platform' => $platform,
            'ids' => self::textArray($moderatedIds),
        ]);
    }

    /** Whether the bot is a moderator of the server; null while the bot has not said, and on platforms where it never does. */
    public function findBotIsModerator(string $platform, string $platformServerId): ?bool
    {
        $statement = $this->pdo->prepare(
            'SELECT bot_is_moderator FROM servers WHERE platform = :platform AND platform_server_id = :platform_server_id',
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);
        // the whole row, since a column that is false could not be told from no row at all
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row['bot_is_moderator'];
    }

    /**
     * Whom the bot leaves alone on the server, or null when the server is not saved.
     *
     * @return array{admins: bool, roleIds: list<string>}|null
     *     admins: the owner and administrators; roleIds: everyone with one of these roles
     */
    public function findExemptions(string $platform, string $platformServerId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT servers.admins_exempt, server_exempt_roles.platform_role_id
             FROM servers LEFT JOIN server_exempt_roles ON server_exempt_roles.server_id = servers.id
             WHERE servers.platform = :platform AND servers.platform_server_id = :platform_server_id',
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);
        // one row for each exempt role; a server without any still comes back once, with no role
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            return null;
        }

        return [
            'admins' => $rows[0]['admins_exempt'],
            'roleIds' => array_values(array_filter(array_column($rows, 'platform_role_id'), 'is_string')),
        ];
    }

    /** Whether the bot leaves the owner and administrators of the server alone. */
    public function setAdminsExempt(string $platform, string $platformServerId, bool $isExempt): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE servers SET admins_exempt = :is_exempt
             WHERE platform = :platform AND platform_server_id = :platform_server_id',
        );
        $statement->bindValue('is_exempt', $isExempt, PDO::PARAM_BOOL);
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->execute();
    }

    /** From now on the bot leaves everyone with the role alone; a role that is exempt already stays so. */
    public function addExemptRole(string $platform, string $platformServerId, string $platformRoleId): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO server_exempt_roles (server_id, platform_role_id)
             SELECT id, :platform_role_id FROM servers
             WHERE platform = :platform AND platform_server_id = :platform_server_id
             ON CONFLICT DO NOTHING',
        );
        $statement->execute([
            'platform_role_id' => $platformRoleId,
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);
    }

    public function removeExemptRole(string $platform, string $platformServerId, string $platformRoleId): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM server_exempt_roles USING servers
             WHERE servers.id = server_exempt_roles.server_id
               AND servers.platform = :platform AND servers.platform_server_id = :platform_server_id
               AND server_exempt_roles.platform_role_id = :platform_role_id',
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
            'platform_role_id' => $platformRoleId,
        ]);
    }

    /**
     * Weekly email summary settings for one server, or null when the server is not saved.
     *
     * @return array{email: ?string, language: string, sentAt: ?string, verifiedAt: ?string}|null
     */
    public function findReportSettings(string $platform, string $platformServerId): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT report_email, CAST(report_language AS TEXT) AS report_language,
                    to_char(GREATEST(report_sent_at, report_manual_sent_at) AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') AS sent_at,
                    to_char(report_email_verified_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') AS verified_at
             FROM servers
             WHERE platform = :platform AND platform_server_id = :platform_server_id",
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'email' => is_string($row['report_email']) && $row['report_email'] !== '' ? $row['report_email'] : null,
            'language' => (string) $row['report_language'],
            'sentAt' => is_string($row['sent_at']) ? $row['sent_at'] : null,
            'verifiedAt' => is_string($row['verified_at']) ? $row['verified_at'] : null,
        ];
    }

    /**
     * Clears the weekly report email and any pending verification token for a server.
     * Deliberately keeps report_verify_sent_at and report_manual_sent_at intact so clearing the address
     * cannot be abused to reset per-server email cooldowns.
     */
    public function clearReportSettings(string $platform, string $platformServerId, string $language): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE servers
             SET report_email = NULL,
                 report_language = CAST(:language AS chat_language),
                 report_email_verified_at = NULL,
                 report_verify_token_hash = NULL,
                 report_verify_expires_at = NULL
             WHERE platform = :platform AND platform_server_id = :platform_server_id',
        );
        $statement->execute([
            'language' => $language,
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);

        return $statement->rowCount() === 1;
    }

    /** Updates only the language for a server whose weekly report address is already verified. */
    public function updateReportLanguage(string $platform, string $platformServerId, string $language): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE servers
             SET report_language = CAST(:language AS chat_language)
             WHERE platform = :platform AND platform_server_id = :platform_server_id',
        );
        $statement->execute([
            'language' => $language,
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * Atomically enforces the per-server verification cooldown and saves a pending weekly-report email
     * with its 24h SHA-256 token hash without holding a DB transaction open across SMTP network I/O.
     *
     * @return array{
     *     status: 'claimed'|'rate_limited'|'missing',
     *     previous: ?array{email: ?string, language: string, verifiedAt: ?string},
     * }
     */
    public function claimPendingReportEmail(
        string $platform,
        string $platformServerId,
        string $email,
        string $language,
        ?string $tokenHash,
        int $cooldownSeconds,
    ): array {
        $hasToken = $tokenHash !== null;
        $statement = $this->pdo->prepare(
            "WITH prev AS (
                 SELECT id, report_email, CAST(report_language AS TEXT) AS report_language, report_email_verified_at
                 FROM servers
                 WHERE platform = :platform AND platform_server_id = :platform_server_id
                 FOR UPDATE
             ), updated AS (
                 UPDATE servers s
                 SET report_email = :email,
                     report_language = CAST(:language AS chat_language),
                     report_email_verified_at = NULL,
                     report_verify_token_hash = :token_hash,
                     report_verify_sent_at = CASE WHEN :has_token THEN now() ELSE s.report_verify_sent_at END,
                     report_verify_expires_at = CASE WHEN :has_token_exp THEN now() + interval '24 hours' ELSE NULL END
                 FROM prev
                 WHERE s.id = prev.id
                   AND (
                       :skip_cooldown
                       OR s.report_verify_sent_at IS NULL
                       OR s.report_verify_sent_at <= now() - make_interval(secs => :cooldown)
                   )
                 RETURNING prev.report_email AS prev_email,
                           prev.report_language AS prev_language,
                           prev.report_email_verified_at AS prev_verified_at
             )
             SELECT (SELECT COUNT(*) FROM prev) AS existed,
                    updated.prev_email,
                    updated.prev_language,
                    updated.prev_verified_at
             FROM (SELECT 1) AS dummy
             LEFT JOIN updated ON true",
        );
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->bindValue('email', $email);
        $statement->bindValue('language', $language);
        $statement->bindValue('token_hash', $tokenHash, $hasToken ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $statement->bindValue('has_token', $hasToken, PDO::PARAM_BOOL);
        $statement->bindValue('has_token_exp', $hasToken, PDO::PARAM_BOOL);
        $statement->bindValue('skip_cooldown', !$hasToken, PDO::PARAM_BOOL);
        $statement->bindValue('cooldown', max(1, $cooldownSeconds), PDO::PARAM_INT);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || (int) ($row['existed'] ?? 0) === 0) {
            return ['status' => 'missing', 'previous' => null];
        }

        if (!is_string($row['prev_language'] ?? null)) {
            return ['status' => 'rate_limited', 'previous' => null];
        }

        return [
            'status' => 'claimed',
            'previous' => [
                'email' => is_string($row['prev_email']) && $row['prev_email'] !== '' ? $row['prev_email'] : null,
                'language' => $row['prev_language'],
                'verifiedAt' => is_string($row['prev_verified_at']) && $row['prev_verified_at'] !== '' ? $row['prev_verified_at'] : null,
            ],
        ];
    }

    /**
     * Restores the previous email/verification state if sending the confirmation email failed over SMTP,
     * while leaving report_verify_sent_at set to prevent rapid retry amplification against an overloaded MTA.
     */
    public function restoreReportEmailAfterFailure(
        string $platform,
        string $platformServerId,
        ?string $previousEmail,
        string $previousLanguage,
        ?string $previousVerifiedAt,
    ): void {
        $statement = $this->pdo->prepare(
            'UPDATE servers
             SET report_email = :email,
                 report_language = CAST(:language AS chat_language),
                 report_email_verified_at = :verified_at,
                 report_verify_token_hash = NULL,
                 report_verify_expires_at = NULL
             WHERE platform = :platform AND platform_server_id = :platform_server_id',
        );
        $statement->bindValue('email', $previousEmail, $previousEmail !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $statement->bindValue('language', $previousLanguage);
        $statement->bindValue('verified_at', $previousVerifiedAt, $previousVerifiedAt !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->execute();
    }

    /**
     * Atomically verifies a single-use 24h email confirmation token hash.
     * Returns the confirmed server info, or null when the token is missing, already used, or expired.
     *
     * @return array{platform: string, name: string, email: string}|null
     */
    public function verifyReportEmailByTokenHash(string $tokenHash): ?array
    {
        $statement = $this->pdo->prepare(
            "UPDATE servers
             SET report_email_verified_at = now(),
                 report_verify_token_hash = NULL,
                 report_verify_expires_at = NULL
             WHERE report_verify_token_hash = :token_hash
               AND status = 'active'
               AND report_verify_expires_at > now()
               AND report_email IS NOT NULL
             RETURNING platform, name, report_email",
        );
        $statement->execute(['token_hash' => $tokenHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        return [
            'platform' => (string) $row['platform'],
            'name' => (string) $row['name'],
            'email' => (string) $row['report_email'],
        ];
    }

    /** Database-backed per-server cooldown check for manual weekly summary sends (cannot be bypassed by dropping cookies). */
    public function hasRecentManualReportSent(string $platform, string $platformServerId, int $cooldownSeconds): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM servers
             WHERE platform = :platform
               AND platform_server_id = :platform_server_id
               AND report_manual_sent_at IS NOT NULL
               AND report_manual_sent_at > now() - make_interval(secs => :seconds)',
        );
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->bindValue('seconds', $cooldownSeconds, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchColumn() !== false;
    }

    /** Database-backed per-server cooldown check for confirmation emails (prevents spamming verification links). */
    public function hasRecentReportVerification(string $platform, string $platformServerId, int $cooldownSeconds): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM servers
             WHERE platform = :platform
               AND platform_server_id = :platform_server_id
               AND report_verify_sent_at IS NOT NULL
               AND report_verify_sent_at > now() - make_interval(secs => :seconds)',
        );
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->bindValue('seconds', $cooldownSeconds, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchColumn() !== false;
    }

    /**
     * Atomically claims a manual "Send test summary now" slot for a verified server outside any SMTP transaction,
     * preventing concurrent sessions from multiplying manual report emails and leaving report_sent_at untouched.
     */
    public function claimManualReportSend(string $platform, string $platformServerId, int $cooldownSeconds): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE servers
             SET report_manual_sent_at = now()
             WHERE platform = :platform
               AND platform_server_id = :platform_server_id
               AND report_email IS NOT NULL
               AND report_email_verified_at IS NOT NULL
               AND (
                   report_manual_sent_at IS NULL
                   OR report_manual_sent_at <= now() - make_interval(secs => :seconds)
               )',
        );
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->bindValue('seconds', max(1, $cooldownSeconds), PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    /** Records that the scheduled weekly email summary was just sent by cron for this server. */
    public function markReportSent(string $platform, string $platformServerId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE servers SET report_sent_at = now()
             WHERE platform = :platform AND platform_server_id = :platform_server_id',
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);
    }

    /** Records a manual "Send test summary now" delivery without affecting the scheduled weekly cron cadence. */
    public function markManualReportSent(string $platform, string $platformServerId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE servers SET report_manual_sent_at = now()
             WHERE platform = :platform AND platform_server_id = :platform_server_id',
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
        ]);
    }

    /**
     * Active servers with a VERIFIED weekly email summary address that are due to receive one.
     *
     * @return list<array{platform: string, platformServerId: string, name: string, email: string, language: string}>
     */
    public function findDueForWeeklyReport(int $cooldownDays = 6, bool $force = false): array
    {
        $dueClause = $force
            ? ''
            : ' AND (report_sent_at IS NULL OR report_sent_at < now() - make_interval(days => :days))';
        $statement = $this->pdo->prepare(
            "SELECT platform, platform_server_id, name, report_email, CAST(report_language AS TEXT) AS report_language
             FROM servers
             WHERE status = 'active'
               AND report_email IS NOT NULL
               AND report_email_verified_at IS NOT NULL$dueClause
             ORDER BY id",
        );

        if (!$force) {
            $statement->bindValue('days', $cooldownDays, PDO::PARAM_INT);
        }

        $statement->execute();

        return array_map(
            static fn(array $row): array => [
                'platform' => (string) $row['platform'],
                'platformServerId' => (string) $row['platform_server_id'],
                'name' => (string) $row['name'],
                'email' => (string) $row['report_email'],
                'language' => (string) $row['report_language'],
            ],
            $statement->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /**
     * Read-only count of removed servers eligible for purge and their bug-report screenshots (used by bin/cleanup.php --dry-run).
     *
     * @return array{servers: int, screenshots: int}
     */
    public function countRemovedWithScreenshots(int $days): array
    {
        $statement = $this->pdo->prepare(
            "WITH doomed AS (
                 SELECT id
                 FROM servers
                 WHERE status = 'removed'
                   AND updated_at < now() - make_interval(days => :days)
             )
             SELECT (SELECT COUNT(*) FROM doomed) AS servers,
                    (SELECT COUNT(DISTINCT b.screenshot_path)
                     FROM bug_reports b
                     JOIN doomed d ON d.id = b.server_id
                     WHERE b.screenshot_path IS NOT NULL AND b.screenshot_path <> '') AS screenshots",
        );
        $statement->bindValue('days', max(1, $days), PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return [
            'servers' => is_array($row) ? (int) ($row['servers'] ?? 0) : 0,
            'screenshots' => is_array($row) ? (int) ($row['screenshots'] ?? 0) : 0,
        ];
    }

    /**
     * Atomically locks and deletes servers removed for more than $days, returning the exact bug-report screenshot paths
     * belonging to the deleted servers so bin/cleanup.php can unlink them after commit with no TOCTOU window.
     *
     * @return array{deleted: int, screenshotPaths: list<string>}
     */
    public function deleteRemovedWithScreenshots(int $days): array
    {
        // updated_at of a removed server is the time the bot left, since nothing changes the row after that
        $lockStmt = $this->pdo->prepare(
            "SELECT id
             FROM servers
             WHERE status = 'removed'
               AND updated_at < now() - make_interval(days => :days)
             FOR UPDATE",
        );
        $lockStmt->bindValue('days', max(1, $days), PDO::PARAM_INT);
        $lockStmt->execute();
        $ids = array_map('intval', $lockStmt->fetchAll(PDO::FETCH_COLUMN));

        if ($ids === []) {
            return ['deleted' => 0, 'screenshotPaths' => []];
        }

        $idArray = self::intArray($ids);

        $shotsStmt = $this->pdo->prepare(
            'SELECT DISTINCT screenshot_path
             FROM bug_reports
             WHERE server_id = ANY (CAST(:ids AS BIGINT[]))
               AND screenshot_path IS NOT NULL
               AND screenshot_path <> \'\'',
        );
        $shotsStmt->execute(['ids' => $idArray]);
        $screenshotPaths = array_values(array_filter(
            $shotsStmt->fetchAll(PDO::FETCH_COLUMN),
            static fn(mixed $path): bool => is_string($path) && $path !== '',
        ));

        $deleteStmt = $this->pdo->prepare(
            'DELETE FROM servers WHERE id = ANY (CAST(:ids AS BIGINT[]))',
        );
        $deleteStmt->execute(['ids' => $idArray]);

        return [
            'deleted' => $deleteStmt->rowCount(),
            'screenshotPaths' => $screenshotPaths,
        ];
    }

    /**
     * Read-only count of expired unverified weekly-report email addresses on active servers (used by bin/cleanup.php --dry-run).
     */
    public function countExpiredUnverifiedReportEmails(): int
    {
        $statement = $this->pdo->query(
            "SELECT COUNT(*)
             FROM servers
             WHERE status = 'active'
               AND report_email_verified_at IS NULL
               AND report_verify_expires_at IS NOT NULL
               AND report_verify_expires_at < now()
               AND (report_email IS NOT NULL OR report_verify_token_hash IS NOT NULL)",
        );

        return (int) $statement->fetchColumn();
    }

    /**
     * Clears expired, unverified weekly-report email addresses and token hashes on active servers so third-party
     * addresses typed in error are not kept indefinitely. Leaves report_verify_sent_at intact for cooldown enforcement.
     */
    public function clearExpiredUnverifiedReportEmails(): int
    {
        $statement = $this->pdo->exec(
            "UPDATE servers
             SET report_email = NULL,
                 report_verify_token_hash = NULL,
                 report_verify_expires_at = NULL
             WHERE status = 'active'
               AND report_email_verified_at IS NULL
               AND report_verify_expires_at IS NOT NULL
               AND report_verify_expires_at < now()
               AND (report_email IS NOT NULL OR report_verify_token_hash IS NOT NULL)",
        );

        return $statement === false ? 0 : $statement;
    }

    /**
     * Formats integers as a PostgreSQL BIGINT[] literal.
     *
     * @param list<int> $values
     */
    private static function intArray(array $values): string
    {
        return '{' . implode(',', array_map(static fn(int $value): string => (string) $value, $values)) . '}';
    }

    /**
     * Formats strings as a PostgreSQL TEXT[] literal with proper double-quote and backslash escaping,
     * so special characters such as commas, braces or quotes cannot break the array syntax.
     *
     * @param list<string> $values
     */
    private static function textArray(array $values): string
    {
        return '{' . implode(',', array_map(
            static fn(string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"',
            $values,
        )) . '}';
    }
}
