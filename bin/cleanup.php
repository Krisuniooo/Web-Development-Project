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
// Running it again changes nothing, and with --dry-run it runs strictly read-only count queries:
// docker compose exec php php bin/cleanup.php --dry-run

const CLEANUP_LOCK_KEY = 4_172_028;

$isDryRun = in_array('--dry-run', $argv, true);
$pdo = null;
$lockHeld = false;
$unlinkFailures = 0;

try {
    $pdo = (new Database())->connect();
    $serverRepo = new ServerRepository($pdo);
    $bugRepo = new BugReportRepository($pdo);
    $eventRepo = new ModerationEventRepository($pdo);

    if ($isDryRun) {
        // Strictly read-only counts so --dry-run never takes write locks or creates WAL dead tuples
        $removed = $serverRepo->countRemovedWithScreenshots(ServerRepository::KEEP_REMOVED_DAYS);
        $expiredBugs = $bugRepo->countOlderThan(BugReportRepository::KEEP_DAYS);
        $events = $eventRepo->countUnstrippedOlderThan(ModerationEventRepository::KEEP_CONTENT_DAYS);
        $expiredEmails = $serverRepo->countExpiredUnverifiedReportEmails();
        $servers = $removed['servers'];
        $bugsDeleted = $expiredBugs['bugs'];
        $screenshotsCount = $removed['screenshots'] + $expiredBugs['screenshots'];
    } else {
        $lockHeld = $pdo->query('SELECT pg_try_advisory_lock(' . CLEANUP_LOCK_KEY . ')')->fetchColumn() === true;

        if (!$lockHeld) {
            Log::line('Cleanup skipped: another cleanup run is already in progress.');
            exit(0);
        }

        // All DB cleanup steps run atomically together; screenshots are unlinked only after commit
        $pdo->beginTransaction();

        $removed = $serverRepo->deleteRemovedWithScreenshots(ServerRepository::KEEP_REMOVED_DAYS);
        $servers = $removed['deleted'];

        $expiredBugs = $bugRepo->deleteOlderThan(BugReportRepository::KEEP_DAYS);
        $bugsDeleted = $expiredBugs['deleted'];
        $events = $eventRepo->stripOlderThan(ModerationEventRepository::KEEP_CONTENT_DAYS);
        $expiredEmails = $serverRepo->clearExpiredUnverifiedReportEmails();
        (new RateLimitRepository($pdo))->pruneOlderThan();

        $screenshotPaths = array_values(array_unique([
            ...$removed['screenshotPaths'],
            ...$expiredBugs['screenshotPaths'],
        ]));
        $screenshotsCount = count($screenshotPaths);

        $pdo->commit();

        $uploader = new ImageUpload();

        foreach ($screenshotPaths as $path) {
            if (!$uploader->delete($path)) {
                $unlinkFailures++;
                Log::line('Cleanup warning: could not unlink screenshot ' . $path);
            }
        }
    }
} catch (Throwable $error) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        try {
            $pdo->rollBack();
        } catch (Throwable) {
        }
    }

    // only the first line: the database can add the row after it, and that holds the text of a message
    Log::line('Cleanup failed: ' . strtok($error->getMessage(), "\n"));
    exit(1);
} finally {
    if ($lockHeld && $pdo instanceof PDO) {
        try {
            $pdo->query('SELECT pg_advisory_unlock(' . CLEANUP_LOCK_KEY . ')');
        } catch (Throwable) {
        }
    }
}

Log::line(sprintf(
    'Cleanup%s: stripped %d events older than %d days, deleted %d servers removed >%d days ago, deleted %d bug reports older than %d days (%d screenshots, %d unlink failures), cleared %d expired unverified report emails',
    $isDryRun ? ' (dry run, nothing changed)' : '',
    $events,
    ModerationEventRepository::KEEP_CONTENT_DAYS,
    $servers,
    ServerRepository::KEEP_REMOVED_DAYS,
    $bugsDeleted,
    BugReportRepository::KEEP_DAYS,
    $screenshotsCount,
    $unlinkFailures,
    $expiredEmails,
));

if ($unlinkFailures > 0) {
    exit(1);
}
