<?php

declare(strict_types=1);

use App\Database;
use App\Log;
use App\Repository\BugReportRepository;
use App\Repository\ModerationEventRepository;
use App\Repository\RateLimitRepository;
use App\Repository\ServerRepository;
use App\Service\ImageUpload;

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Removes data that is kept longer than needed: retention windows live next to the data in each repository.
// The cron service in docker-compose.yaml runs it once a day and mounts uploads-data so screenshot files are unlinked too.
// Running it again changes nothing, and with --dry-run it only counts what it would remove:
// docker compose exec php php bin/cleanup.php --dry-run

$isDryRun = in_array('--dry-run', $argv, true);

try {
    $pdo = (new Database())->connect();
    $serverRepo = new ServerRepository($pdo);
    $bugRepo = new BugReportRepository($pdo);
    $eventRepo = new ModerationEventRepository($pdo);

    // all DB cleanup steps together or not at all; dry run rolls back and leaves disk files untouched
    $pdo->beginTransaction();

    // collect screenshot paths of bug reports belonging to removed servers before CASCADE deletes their rows
    $removedServerShots = $serverRepo->findScreenshotPathsForRemovedServers(ServerRepository::KEEP_REMOVED_DAYS);
    $servers = $serverRepo->deleteRemovedFor(ServerRepository::KEEP_REMOVED_DAYS);

    $expiredBugs = $bugRepo->deleteOlderThan(BugReportRepository::KEEP_DAYS);
    $events = $eventRepo->stripOlderThan(ModerationEventRepository::KEEP_CONTENT_DAYS);
    (new RateLimitRepository($pdo))->pruneOlderThan();

    $screenshotPaths = array_values(array_unique([...$removedServerShots, ...$expiredBugs['screenshotPaths']]));

    if ($isDryRun) {
        $pdo->rollBack();
    } else {
        $pdo->commit();
        $uploader = new ImageUpload();

        foreach ($screenshotPaths as $path) {
            $uploader->delete($path);
        }
    }
} catch (Throwable $error) {
    // only the first line: the database can add the row after it, and that holds the text of a message
    Log::line('Cleanup failed: ' . strtok($error->getMessage(), "\n"));
    exit(1);
}

Log::line(sprintf(
    'Cleanup%s: stripped %d events older than %d days, deleted %d servers removed >%d days ago, deleted %d bug reports older than %d days (%d screenshots)',
    $isDryRun ? ' (dry run, nothing changed)' : '',
    $events,
    ModerationEventRepository::KEEP_CONTENT_DAYS,
    $servers,
    ServerRepository::KEEP_REMOVED_DAYS,
    $expiredBugs['deleted'],
    BugReportRepository::KEEP_DAYS,
    count($screenshotPaths),
));
