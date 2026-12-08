<?php

declare(strict_types=1);

namespace App\Repository;

use App\Model\BugReport;
use DateTimeImmutable;
use PDO;
use RuntimeException;

/** Persistence for server-scoped bug reports (stores only a relative screenshot path, never binary file data). */
final class BugReportRepository
{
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
             RETURNING id, server_id, reporter_platform_id, reporter_name, title, description, screenshot_path, created_at",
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

        return new BugReport(
            id: (int) $row['id'],
            serverId: (int) $row['server_id'],
            reporterPlatformId: (string) $row['reporter_platform_id'],
            reporterName: (string) $row['reporter_name'],
            title: (string) $row['title'],
            description: (string) $row['description'],
            screenshotPath: is_string($row['screenshot_path']) ? $row['screenshot_path'] : null,
            createdAt: is_string($row['created_at']) ? new DateTimeImmutable($row['created_at']) : null,
        );
    }
}
