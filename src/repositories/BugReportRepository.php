<?php

declare(strict_types=1);

namespace App\Repository;

use App\Model\BugReport;
use DateTimeImmutable;
use PDO;
use RuntimeException;

/**
 * Persistence for bug reports and admin read queries backed by the bug_report_overview and wrong_decision_events SQL views.
 */
final class BugReportRepository
{
    // bug reports and their screenshots are automatically removed by bin/cleanup.php after this many days
    public const KEEP_DAYS = 90;

    public function __construct(private PDO $pdo)
    {
    }

    public function create(
        string $platform,
        string $platformServerId,
        string $reporterPlatformId,
        string $reporterName,
        string $title,
        string $description,
        ?string $screenshotPath,
    ): BugReport {
        $statement = $this->pdo->prepare(
            "INSERT INTO bug_reports (server_id, reporter_platform_id, reporter_name, title, description, screenshot_path)
             SELECT id, :reporter_id, :reporter_name, :title, :description, :screenshot_path
             FROM servers
             WHERE platform = :platform AND platform_server_id = :platform_server_id
             RETURNING id, server_id, reporter_platform_id, reporter_name, title, description,
                       screenshot_path, status, created_at, updated_at",
        );
        $statement->execute([
            'platform' => $platform,
            'platform_server_id' => $platformServerId,
            'reporter_id' => $reporterPlatformId,
            'reporter_name' => $reporterName,
            'title' => $title,
            'description' => $description,
            'screenshot_path' => $screenshotPath,
        ]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new RuntimeException('Server not found when saving bug report');
        }

        return self::hydrate($row);
    }

    /**
     * Atomically checks the per-server daily quota under a FOR UPDATE lock on the parent server row and inserts
     * the bug report. Returns null when the quota is already reached (preventing concurrent-session bypasses).
     */
    public function createWithinDailyLimit(
        string $platform,
        string $platformServerId,
        string $reporterPlatformId,
        string $reporterName,
        string $title,
        string $description,
        ?string $screenshotPath,
        int $maxPerServer,
        int $hours = 24,
    ): ?BugReport {
        $this->pdo->beginTransaction();

        try {
            $serverStmt = $this->pdo->prepare(
                "SELECT id FROM servers
                 WHERE platform = :platform AND platform_server_id = :platform_server_id AND status = 'active'
                 FOR UPDATE",
            );
            $serverStmt->execute([
                'platform' => $platform,
                'platform_server_id' => $platformServerId,
            ]);
            $serverId = $serverStmt->fetchColumn();

            if ($serverId === false) {
                $this->pdo->rollBack();
                throw new RuntimeException('Server not found when saving bug report');
            }

            $countStmt = $this->pdo->prepare(
                'SELECT COUNT(*)
                 FROM bug_reports
                 WHERE server_id = :server_id
                   AND created_at > now() - make_interval(hours => :hours)',
            );
            $countStmt->bindValue('server_id', (int) $serverId, PDO::PARAM_INT);
            $countStmt->bindValue('hours', max(1, $hours), PDO::PARAM_INT);
            $countStmt->execute();

            if ((int) $countStmt->fetchColumn() >= max(1, $maxPerServer)) {
                $this->pdo->rollBack();

                return null;
            }

            $insertStmt = $this->pdo->prepare(
                'INSERT INTO bug_reports (server_id, reporter_platform_id, reporter_name, title, description, screenshot_path)
                 VALUES (:server_id, :reporter_id, :reporter_name, :title, :description, :screenshot_path)
                 RETURNING id, server_id, reporter_platform_id, reporter_name, title, description,
                           screenshot_path, status, created_at, updated_at',
            );
            $insertStmt->execute([
                'server_id' => (int) $serverId,
                'reporter_id' => $reporterPlatformId,
                'reporter_name' => $reporterName,
                'title' => $title,
                'description' => $description,
                'screenshot_path' => $screenshotPath,
            ]);
            $row = $insertStmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                $this->pdo->rollBack();
                throw new RuntimeException('Could not insert bug report');
            }

            $this->pdo->commit();

            return self::hydrate($row);
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }

    /**
     * Lists bug reports across all servers via the bug_report_overview SQL view.
     *
     * @return list<BugReport>
     */
    public function findAll(?string $status = null, int $limit = 100): array
    {
        $hasStatus = $status !== null && in_array($status, BugReport::STATUSES, true);
        $where = $hasStatus ? 'WHERE status = :status' : '';

        $statement = $this->pdo->prepare(
            "SELECT id, server_id, platform, server_name, reporter_platform_id, reporter_name,
                    title, description, screenshot_path, status, created_at, updated_at
             FROM bug_report_overview
             $where
             ORDER BY status ASC, created_at DESC, id DESC
             LIMIT :limit",
        );

        if ($hasStatus) {
            $statement->bindValue('status', $status);
        }

        $statement->bindValue('limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $statement->execute();

        return array_map(self::hydrate(...), $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{all: int, open: int, resolved: int} */
    public function countByStatus(): array
    {
        $counts = ['all' => 0, 'open' => 0, 'resolved' => 0];
        $rows = $this->pdo->query('SELECT status, COUNT(*) AS total FROM bug_reports GROUP BY status')->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            $total = (int) ($row['total'] ?? 0);

            if (isset($counts[$status])) {
                $counts[$status] = $total;
            }

            $counts['all'] += $total;
        }

        return $counts;
    }

    public function findById(int $id): ?BugReport
    {
        $statement = $this->pdo->prepare(
            'SELECT id, server_id, platform, server_name, reporter_platform_id, reporter_name,
                    title, description, screenshot_path, status, created_at, updated_at
             FROM bug_report_overview
             WHERE id = :id',
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrate($row) : null;
    }

    public function updateStatus(int $id, string $status): bool
    {
        if (!in_array($status, BugReport::STATUSES, true)) {
            return false;
        }

        $statement = $this->pdo->prepare('UPDATE bug_reports SET status = :status WHERE id = :id');
        $statement->execute(['status' => $status, 'id' => $id]);

        return $statement->rowCount() > 0;
    }

    /** @return array{deleted: bool, screenshotPath: ?string} */
    public function deleteById(int $id): array
    {
        $statement = $this->pdo->prepare('DELETE FROM bug_reports WHERE id = :id RETURNING screenshot_path');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return ['deleted' => false, 'screenshotPath' => null];
        }

        return [
            'deleted' => true,
            'screenshotPath' => is_string($row['screenshot_path']) ? $row['screenshot_path'] : null,
        ];
    }

    /**
     * Reads wrong-decision moderation events via the wrong_decision_events SQL view for /admin?tab=flagged.
     *
     * @return list<array{
     *     id: int, platform: string, serverName: string, channelName: string, language: string,
     *     category: string, level: string, model: string, action: string, content: ?string,
     *     score: ?float, authorName: ?string, createdAt: ?DateTimeImmutable, markedWrongAt: ?DateTimeImmutable
     * }>
     */
    public function findWrongDecisions(?string $category = null, int $limit = 100): array
    {
        $hasCategory = $category !== null && $category !== '';
        $where = $hasCategory ? 'WHERE category::text = :category' : '';

        $statement = $this->pdo->prepare(
            "SELECT id, platform, server_name, channel_name, language, category, level, model,
                    action, content, score, author_name, created_at, marked_wrong_at
             FROM wrong_decision_events
             $where
             ORDER BY marked_wrong_at DESC NULLS LAST, id DESC
             LIMIT :limit",
        );

        if ($hasCategory) {
            $statement->bindValue('category', $category);
        }

        $statement->bindValue('limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $statement->execute();

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'platform' => (string) $row['platform'],
            'serverName' => (string) $row['server_name'],
            'channelName' => (string) $row['channel_name'],
            'language' => (string) $row['language'],
            'category' => (string) $row['category'],
            'level' => (string) $row['level'],
            'model' => (string) $row['model'],
            'action' => (string) $row['action'],
            'content' => is_string($row['content'] ?? null) ? $row['content'] : null,
            'score' => $row['score'] !== null ? (float) $row['score'] : null,
            'authorName' => is_string($row['author_name'] ?? null) ? $row['author_name'] : null,
            'createdAt' => is_string($row['created_at'] ?? null) ? new DateTimeImmutable($row['created_at']) : null,
            'markedWrongAt' => is_string($row['marked_wrong_at'] ?? null) ? new DateTimeImmutable($row['marked_wrong_at']) : null,
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function countWrongDecisions(?string $category = null): int
    {
        if ($category === null || $category === '') {
            return (int) $this->pdo->query('SELECT COUNT(*) FROM wrong_decision_events')->fetchColumn();
        }

        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM wrong_decision_events WHERE category::text = :category');
        $statement->execute(['category' => $category]);

        return (int) $statement->fetchColumn();
    }

    /** Counts bug reports submitted for one server within the last $hours (used for per-server daily rate limiting). */
    public function countRecentForServer(string $platform, string $platformServerId, int $hours = 24): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM bug_reports b
             JOIN servers s ON s.id = b.server_id
             WHERE s.platform = :platform
               AND s.platform_server_id = :platform_server_id
               AND b.created_at > now() - make_interval(hours => :hours)',
        );
        $statement->bindValue('platform', $platform);
        $statement->bindValue('platform_server_id', $platformServerId);
        $statement->bindValue('hours', max(1, $hours), PDO::PARAM_INT);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * Read-only count of bug reports older than $days and their screenshots (used by bin/cleanup.php --dry-run).
     *
     * @return array{bugs: int, screenshots: int}
     */
    public function countOlderThan(int $days = self::KEEP_DAYS): array
    {
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) AS bugs,
                    COUNT(DISTINCT screenshot_path) FILTER (WHERE screenshot_path IS NOT NULL AND screenshot_path <> '') AS screenshots
             FROM bug_reports
             WHERE created_at < now() - make_interval(days => :days)",
        );
        $statement->bindValue('days', max(1, $days), PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return [
            'bugs' => is_array($row) ? (int) ($row['bugs'] ?? 0) : 0,
            'screenshots' => is_array($row) ? (int) ($row['screenshots'] ?? 0) : 0,
        ];
    }

    /**
     * Deletes bug reports older than $days and returns any stored relative screenshot paths to unlink after commit.
     *
     * @return array{deleted: int, screenshotPaths: list<string>}
     */
    public function deleteOlderThan(int $days = self::KEEP_DAYS): array
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM bug_reports
             WHERE created_at < now() - make_interval(days => :days)
             RETURNING screenshot_path',
        );
        $statement->bindValue('days', max(1, $days), PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_COLUMN);

        return [
            'deleted' => count($rows),
            'screenshotPaths' => array_values(array_filter(
                $rows,
                static fn(mixed $path): bool => is_string($path) && $path !== '',
            )),
        ];
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): BugReport
    {
        return new BugReport(
            id: (int) $row['id'],
            serverId: (int) $row['server_id'],
            reporterPlatformId: (string) $row['reporter_platform_id'],
            reporterName: (string) $row['reporter_name'],
            title: (string) $row['title'],
            description: (string) $row['description'],
            screenshotPath: is_string($row['screenshot_path']) ? $row['screenshot_path'] : null,
            createdAt: is_string($row['created_at'] ?? null) ? new DateTimeImmutable($row['created_at']) : null,
            status: is_string($row['status'] ?? null) ? $row['status'] : BugReport::STATUS_OPEN,
            platform: is_string($row['platform'] ?? null) ? $row['platform'] : null,
            serverName: is_string($row['server_name'] ?? null) ? $row['server_name'] : null,
            updatedAt: is_string($row['updated_at'] ?? null) ? new DateTimeImmutable($row['updated_at']) : null,
        );
    }
}
